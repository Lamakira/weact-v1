import { ref, computed, type Ref, type ComputedRef } from 'vue'
import { faceApi } from '../services/faceApi'
import type { FacePhoto, AlbumPhotoResult } from '../types'
import { getApiErrorDetails, getApiErrorMessage } from '@/features/auth/services/authApi'
import { createSharedCachedResource } from '@/lib/createSharedCachedResource'

// Absolute UI ceiling for album photos (the Élite maximum).
// Subscription-tier enforcement is the backend's job; this is a soft client-side
// safety net only.
const ABSOLUTE_ALBUM_UPLOAD_CEILING = 6

// Allowed file types
const ALLOWED_TYPES = ['image/jpeg', 'image/png']
const MAX_FILE_SIZE = 15 * 1024 * 1024 // 15 Mo
const PHOTO_ALBUM_CACHE_TTL_MS = 5 * 60 * 1000

const photoAlbumResource = createSharedCachedResource<FacePhoto[]>({
  key: 'face-photo-album',
  initialValue: [],
  ttlMs: PHOTO_ALBUM_CACHE_TTL_MS,
  load: async () => {
    const response = await faceApi.getAlbumPhotos()
    return response.data
  },
  getErrorMessage: getApiErrorMessage,
})

interface UsePhotoAlbumReturn {
  photos: Ref<FacePhoto[]>
  isLoading: Ref<boolean>
  isUploading: Ref<boolean>
  isDeleting: Ref<boolean>
  isReordering: Ref<boolean>
  error: Ref<string | null>
  photoCount: ComputedRef<number>
  canAddMore: ComputedRef<boolean>
  isFull: ComputedRef<boolean>
  fetchPhotos: () => Promise<void>
  addPhoto: (file: File) => Promise<AlbumPhotoResult>
  deletePhoto: (photoId: string) => Promise<AlbumPhotoResult>
  reorderPhotos: (newOrder: string[]) => Promise<void>
  validateFile: (file: File) => { valid: boolean; error?: string }
}

/**
 * Composable for Face album photo operations
 */
export function usePhotoAlbum(): UsePhotoAlbumReturn {
  const photos = photoAlbumResource.data
  const isLoading = photoAlbumResource.isLoading
  const isUploading = ref(false)
  const isDeleting = ref(false)
  const isReordering = ref(false)
  const error = photoAlbumResource.error

  // Computed properties
  const photoCount = computed(() => photos.value.length)
  const canAddMore = computed(() => photos.value.length < ABSOLUTE_ALBUM_UPLOAD_CEILING)
  const isFull = computed(() => photos.value.length >= ABSOLUTE_ALBUM_UPLOAD_CEILING)

  /**
   * Validate file before upload
   */
  function validateFile(file: File): { valid: boolean; error?: string } {
    if (!ALLOWED_TYPES.includes(file.type)) {
      return {
        valid: false,
        error: 'Le fichier doit être au format JPG ou PNG',
      }
    }

    if (file.size > MAX_FILE_SIZE) {
      return {
        valid: false,
        error: 'Le fichier ne doit pas dépasser 15 Mo.',
      }
    }

    return { valid: true }
  }

  /**
   * Fetch all album photos
   */
  async function fetchPhotos(): Promise<void> {
    await photoAlbumResource.fetch()
  }

  /**
   * Add a new photo to the album
   */
  async function addPhoto(file: File): Promise<AlbumPhotoResult> {
    // Album full-check is owned by the backend (entitlement-resolved limit).
    // The composable no longer enforces it client-side — AlbumQuotaReachedException
    // (HTTP 422, code ALBUM_QUOTA_REACHED) is the canonical signal.

    // Validate file
    const validation = validateFile(file)
    if (!validation.valid) {
      error.value = validation.error ?? 'Fichier invalide'
      return {
        success: false,
        message: validation.error,
      }
    }

    isUploading.value = true
    error.value = null

    try {
      const response = await faceApi.addAlbumPhoto(file)
      photoAlbumResource.mutate((current) => [...current, response.data])

      return {
        success: true,
        data: response.data,
        message: response.message,
      }
    } catch (err) {
      const errors = getApiErrorDetails(err)
      const message = getApiErrorMessage(err)
      error.value = message

      return {
        success: false,
        errors,
        message,
      }
    } finally {
      isUploading.value = false
    }
  }

  /**
   * Delete a photo from the album
   */
  async function deletePhoto(photoId: string): Promise<AlbumPhotoResult> {
    isDeleting.value = true
    error.value = null

    try {
      await faceApi.deleteAlbumPhoto(photoId)

      // Round 2 P9 — combine the splice + position-rebuild into one setData call.
      // The previous code issued two setData calls: a splice (skipped if photo
      // wasn't in cache) followed by a position rebuild that operated on the
      // unchanged array when findIndex returned -1, wasting one cache mutation.
      // If the photo isn't in the local cache (cross-device delete + stale cache),
      // we treat the backend success as authoritative and leave the local cache
      // alone — the next fetchPhotos() will reconcile.
      const index = photos.value.findIndex((p) => p.id === photoId)
      if (index !== -1) {
        const nextPhotos = [...photos.value]
        nextPhotos.splice(index, 1)
        photoAlbumResource.setData(
          nextPhotos.map((photo, idx) => ({ ...photo, position: idx + 1 })),
        )
      }

      return {
        success: true,
        message: 'Photo supprimée de l\'album',
      }
    } catch (err) {
      const errors = getApiErrorDetails(err)
      const message = getApiErrorMessage(err)
      error.value = message

      return {
        success: false,
        errors,
        message,
      }
    } finally {
      isDeleting.value = false
    }
  }

  /**
   * Reorder photos in the album
   */
  async function reorderPhotos(newOrder: string[]): Promise<void> {
    isReordering.value = true
    error.value = null

    // Store original order in case of failure
    const originalPhotos = [...photos.value]

    // Optimistically update local state
    const reorderedPhotos = newOrder
      .map((id, index) => {
        const photo = photos.value.find((p) => p.id === id)
        if (photo) {
          return { ...photo, position: index + 1 }
        }
        return null
      })
      .filter((p): p is FacePhoto => p !== null)

    photoAlbumResource.setData(reorderedPhotos)

    try {
      const response = await faceApi.reorderAlbumPhotos(newOrder)
      photoAlbumResource.setData(response.data)
    } catch (err) {
      // Rollback on failure
      photoAlbumResource.setData(originalPhotos)
      error.value = getApiErrorMessage(err)
    } finally {
      isReordering.value = false
    }
  }

  return {
    photos,
    isLoading,
    isUploading,
    isDeleting,
    isReordering,
    error,
    photoCount,
    canAddMore,
    isFull,
    fetchPhotos,
    addPhoto,
    deletePhoto,
    reorderPhotos,
    validateFile,
  }
}
