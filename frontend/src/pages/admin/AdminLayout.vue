<script setup lang="ts">
/**
 * AdminLayout
 * Wrapper layout for all admin dashboard pages.
 * Uses DashboardLayout with admin-specific sidebar items.
 * Child routes render via <router-view> in the content area.
 */
import { computed } from 'vue'
import { LayoutDashboard, FileText, ShieldCheck, Briefcase, CalendarCheck, UserCheck, Building, TrendingUp, Scale, MessageCircle, Ban, CreditCard, Gavel, Lock } from 'lucide-vue-next'
import { useAdminAuth } from '@/features/admin/composables/useAdminAuth'
import { useAdminAuthStore } from '@/stores/adminAuth'
import { DashboardLayout, KeepAliveRouterView, type SidebarItem } from '@/components/layout'
import AdminAlertBar from '@/features/admin/components/AdminAlertBar.vue'

const adminAuthStore = useAdminAuthStore()
const { logout, isLoading } = useAdminAuth()

// Sidebar navigation items for admin dashboard
const allSidebarItems: SidebarItem[] = [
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
  { label: 'Suspensions UGC', icon: Ban, to: '/admin/ugc/suspensions' },
  { label: 'Abonnements', icon: CreditCard, to: '/admin/subscriptions' },
  { label: 'Finances', icon: TrendingUp, to: '/admin/finance' },
  { label: 'Sécurité', icon: Lock, to: '/admin/security' },
]

const sidebarItems = computed(() =>
  allSidebarItems.filter((item) => {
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
