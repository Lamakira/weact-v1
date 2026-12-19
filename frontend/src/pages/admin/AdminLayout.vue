<script setup lang="ts">
/**
 * AdminLayout
 * Wrapper layout for all admin dashboard pages.
 * Uses DashboardLayout with admin-specific sidebar items.
 * Child routes render via <router-view> in the content area.
 */
import { computed, onMounted } from 'vue'
import { LayoutDashboard, FileText, ShieldCheck, Briefcase, CalendarCheck, UserCheck, Building, TrendingUp, Scale, MessageCircle, Ban, CreditCard, Gavel, Lock, PackageX, SearchCheck, Flag } from 'lucide-vue-next'
import { useAdminAuth } from '@/features/admin/composables/useAdminAuth'
import { useAdminPriceReviewCount } from '@/features/admin/composables/useAdminPriceReviewCount'
import { useAdminReliabilityReportCount } from '@/features/admin/composables/useAdminReliabilityReportCount'
import { useAdminUgcDisputeCount } from '@/features/admin/composables/useAdminUgcDisputeCount'
import { useAdminAuthStore } from '@/stores/adminAuth'
import { DashboardLayout, KeepAliveRouterView, type SidebarItem } from '@/components/layout'
import AdminAlertBar from '@/features/admin/components/AdminAlertBar.vue'

const adminAuthStore = useAdminAuthStore()
const { logout, isLoading } = useAdminAuth()
const { openCount: openUgcDisputes, refresh: refreshUgcDisputeCount } = useAdminUgcDisputeCount()
const { openCount: openPriceReviews, refresh: refreshPriceReviewCount } = useAdminPriceReviewCount()
const { openCount: openReliabilityReports, refresh: refreshReliabilityReportCount } = useAdminReliabilityReportCount()

// Même droit que les pages : les routes des compteurs sont refusées aux éditeurs.
onMounted(() => {
  if (adminAuthStore.isEditor) return
  void refreshPriceReviewCount()
  void refreshUgcDisputeCount()
  void refreshReliabilityReportCount()
})

// Sidebar navigation items for admin dashboard
const allSidebarItems = computed((): SidebarItem[] => [
  { label: 'Dashboard', icon: LayoutDashboard, to: '/admin/dashboard' },
  { label: 'Articles', icon: FileText, to: '/admin/articles' },
  { label: 'Faces', icon: UserCheck, to: '/admin/faces' },
  { label: 'Producteurs', icon: Building, to: '/admin/producers' },
  { label: 'Admins', icon: ShieldCheck, to: '/admin/admins' },
  { label: 'Missions', icon: Briefcase, to: '/admin/missions' },
  { label: 'Réservations', icon: CalendarCheck, to: '/admin/bookings' },
  { label: 'Faces à contacter', icon: MessageCircle, to: '/admin/engagements' },
  { label: 'Litiges missions', icon: Scale, to: '/admin/attendance-disputes' },
  { label: 'Litiges réservations', icon: Gavel, to: '/admin/booking-disputes' },
  // Compteur inconnu (chargement, échec) : aucun badge.
  { label: 'Demandes à vérifier', icon: SearchCheck, to: '/admin/ugc/price-reviews', badge: openPriceReviews.value ?? undefined },
  { label: 'Litiges UGC', icon: PackageX, to: '/admin/ugc/disputes', badge: openUgcDisputes.value ?? undefined },
  { label: 'Suspensions UGC', icon: Ban, to: '/admin/ugc/suspensions' },
  { label: 'Signalements de fiabilité', icon: Flag, to: '/admin/ugc/reliability-reports', badge: openReliabilityReports.value ?? undefined },
  { label: 'Abonnements', icon: CreditCard, to: '/admin/subscriptions' },
  { label: 'Finances', icon: TrendingUp, to: '/admin/finance' },
  { label: 'Sécurité', icon: Lock, to: '/admin/security' },
])

const sidebarItems = computed(() =>
  allSidebarItems.value.filter((item) => {
    if (item.to === '/admin/admins') return adminAuthStore.isSuperAdmin
    if (adminAuthStore.isEditor) return item.to === '/admin/articles' || item.to === '/admin/security'
    return true
  }),
)

async function handleLogout(): Promise<void> {
  await logout()
}
</script>

<template>
  <DashboardLayout
    :sidebar-items="sidebarItems"
    title="Administration"
    :user-email="adminAuthStore.adminEmail"
    :user-name="adminAuthStore.adminName"
    :is-logging-out="isLoading"
    :show-notifications="false"
    @logout="handleLogout"
  >
    <!-- Alertes d'administration (panne d'envoi d'e-mails) : refusées aux éditeurs -->
    <template v-if="!adminAuthStore.isEditor" #alerts>
      <AdminAlertBar />
    </template>

    <!-- Child routes render here — meta.keepAlive-driven caching + page
         transitions live in the shared KeepAliveRouterView (see its header). -->
    <KeepAliveRouterView />
  </DashboardLayout>
</template>
