import { ref, computed, type Ref, type ComputedRef } from 'vue'
import { faceApi } from '../services/faceApi'
import type { PresentationVideoInfo, PresentationVideoResult, VideoUploadProgress } from '../types'
import { getApiErrorDetails, getApiErrorMessage } from '@/features/auth/services/authApi'
import { createSharedCachedResource } from '@/lib/createSharedCachedResource'

// Allowed video file types
const ALLOWED_TYPES = ['video/mp4', 'video/quicktime', 'video/x-msvideo', 'video/avi']
const ALLOWED_EXTENSIONS = ['.mp4', '.mov', '.avi']
const MAX_FILE_SIZE = 100 * 1024 * 1024 // 100 Mo
const MAX_DURATION_SECONDS = 120 // 2 minutes
const PRESENTATION_VIDEO_CACHE_TTL_MS = 5 * 60 * 1000

const presentationVideoResource = createSharedCachedResource<PresentationVideoInfo | null>({
  key: 'face-presentation-video',
  initialValue: null,
  ttlMs: PRESENTATION_VIDEO_CACHE_TTL_MS,
  load: async () => {
    const response = await faceApi.getPresentationVideo()
    return response.data
  },
  getErrorMessage: getApiErrorMessage,
})

interface UsePresentationVideoReturn {
  videoInfo: Ref<PresentationVideoInfo | null>
  isLoading: Ref<boolean>
  isUploading: Ref<boolean>
  isDeleting: Ref<boolean>
  error: Ref<string | null>
  uploadProgress: Ref<VideoUploadProgress | null>
  hasVideo: ComputedRef<boolean>
  videoUrl: ComputedRef<string | null>
  thumbnailUrl: ComputedRef<string | null>
  fetchVideoInfo: () => Promise<void>
  uploadVideo: (file: File) => Promise<PresentationVideoResult>
  deleteVideo: () => Promise<PresentationVideoResult>
  validateFile: (file: File) => { valid: boolean; error?: string }
  validateDuration: (file: File) => Promise<{ valid: boolean; error?: string }>
}

/**
 * Composable for Face presentation video operations
 */
export function usePresentationVideo(): UsePresentationVideoReturn {
  const videoInfo = presentationVideoResource.data
  const isLoading = presentationVideoResource.isLoading
  const isUploading = ref(false)
  const isDeleting = ref(false)
  const error = presentationVideoResource.error
  const uploadProgress = ref<VideoUploadProgress | null>(null)

  // Computed properties
  const hasVideo = computed(() => !!videoInfo.value?.presentation_video_url)
  const videoUrl = computed(() => videoInfo.value?.presentation_video_url ?? null)
  const thumbnailUrl = computed(() => videoInfo.value?.presentation_video_thumbnail_url ?? null)

  /**
   * Validate file type and size before upload
   */
  function validateFile(file: File): { valid: boolean; error?: string } {
    // Check file extension
    const fileName = file.name.toLowerCase()
    const hasValidExtension = ALLOWED_EXTENSIONS.some((ext) => fileName.endsWith(ext))
    if (!hasValidExtension) {
      return {
        valid: false,
        error: 'Format non supporté (MP4, MOV, AVI uniquement)',
      }
    }

    // Check MIME type
    if (!ALLOWED_TYPES.includes(file.type)) {
      return {
        valid: false,
        error: 'Format non supporté (MP4, MOV, AVI uniquement)',
      }
    }

    // Check file size
    if (file.size > MAX_FILE_SIZE) {
      return {
        valid: false,
        error: 'Vidéo trop volumineuse (max 100 Mo).',
      }
    }

    return { valid: true }
  }

  /**
   * Validate video duration (client-side check before upload)
   */
  async function validateDuration(file: File): Promise<{ valid: boolean; error?: string }> {
    return new Promise((resolve) => {
      const video = document.createElement('video')
      video.preload = 'metadata'

      video.onloadedmetadata = () => {
        URL.revokeObjectURL(video.src)
        if (video.duration > MAX_DURATION_SECONDS) {
          resolve({
            valid: false,
            error: 'Vidéo trop longue (max 2 minutes)',
          })
        } else {
          resolve({ valid: true })
        }
      }

      video.onerror = () => {
        URL.revokeObjectURL(video.src)
        // If we can't read metadata, let the server validate
        resolve({ valid: true })
      }

      video.src = URL.createObjectURL(file)
    })
  }

  /**
   * Fetch the current presentation video info
   */
  async function fetchVideoInfo(): Promise<void> {
    await presentationVideoResource.fetch()
  }

  /**
   * Upload a new presentation video
   */
  async function uploadVideo(file: File): Promise<PresentationVideoResult> {
    // Validate file first
    const fileValidation = validateFile(file)
    if (!fileValidation.valid) {
      error.value = fileValidation.error ?? 'Fichier invalide'
      return {
        success: false,
        message: fileValidation.error,
      }
    }

    // Validate duration (client-side)
    const durationValidation = await validateDuration(file)
    if (!durationValidation.valid) {
      error.value = durationValidation.error ?? 'Durée invalide'
      return {
        success: false,
        message: durationValidation.error,
      }
    }

    isUploading.value = true
    error.value = null
    uploadProgress.value = { loaded: 0, total: file.size, percentage: 0 }

    try {
      const response = await faceApi.uploadPresentationVideo(file, (progress) => {
        uploadProgress.value = progress
      })
      presentationVideoResource.setData(response.data)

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
      uploadProgress.value = null
    }
  }

  /**
   * Delete the current presentation video
   */
  async function deleteVideo(): Promise<PresentationVideoResult> {
    isDeleting.value = true
    error.value = null

    try {
      const response = await faceApi.deletePresentationVideo()
      const emptyVideoInfo = {
        presentation_video_url: null,
        presentation_video_thumbnail_url: null,
      }
      presentationVideoResource.setData(emptyVideoInfo)

      return {
        success: true,
        data: emptyVideoInfo,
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
      isDeleting.value = false
    }
  }

  return {
    videoInfo,
    isLoading,
    isUploading,
    isDeleting,
    error,
    uploadProgress,
    hasVideo,
    videoUrl,
    thumbnailUrl,
    fetchVideoInfo,
    uploadVideo,
    deleteVideo,
    validateFile,
    validateDuration,
  }
}
