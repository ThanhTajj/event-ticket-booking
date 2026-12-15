<script setup>
import { computed } from 'vue'

const currentYear = computed(() => new Date().getFullYear())
</script>

<template>
  <footer class="app-footer">
    <div class="footer-inner">
      <div class="footer-brand">
        <RouterLink class="brand" to="/" aria-label="Trang chủ Event Booking">
          <span class="brand-mark" aria-hidden="true">EB</span>
          <span>Event Booking</span>
        </RouterLink>
        <p>
          Khám phá sự kiện và quản lý vé đã đặt trên cùng một nền tảng.
        </p>
      </div>

      <nav class="footer-navigation" aria-label="Điều hướng chân trang">
        <RouterLink to="/">Trang chủ</RouterLink>
        <RouterLink to="/events">Sự kiện</RouterLink>
        <RouterLink to="/my-bookings">Vé đã đặt</RouterLink>
      </nav>
    </div>

    <div class="footer-bottom">
      <p>&copy; {{ currentYear }} Event Booking. Bảo lưu mọi quyền.</p>
    </div>
  </footer>
</template>
