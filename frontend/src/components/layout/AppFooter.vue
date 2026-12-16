<script setup>
import { computed } from 'vue'

const currentYear = computed(() => new Date().getFullYear())
</script>

<template>
  <footer class="app-footer">
    <div class="footer-inner">
      <div class="footer-brand">
        <RouterLink class="brand" to="/" aria-label="Trang chủ Event Booking">
          <span>Event Booking</span>
        </RouterLink>
        <p>
          Khám phá sự kiện và quản lý vé đã đặt trên cùng một nền tảng.
        </p>
      </div>
      <div>
        <span style="font-weight: 800;">Điều khoản sử dụng và chính sách bảo mật</span>
        <p style="margin-top: var(--space-3); color: #94a3b8;">Điều khoản sử dụng cho khách hàng</p>
        <p style="color: #94a3b8;">Điều khoản sử dụng cho ban tổ chức</p>
      </div>
      <div>
        <span style="font-weight: 800;">Liên hệ</span>
        <div style="margin-top: var(--space-3); color: #94a3b8;">1900.1234</div>
        <div style="color: #94a3b8;">support@eventbooking.com</div>
      </div>
    </div>

    <div class="footer-bottom">
      <p>&copy; {{ currentYear }} Event Booking. Bảo lưu mọi quyền.</p>
    </div>
  </footer>
</template>
