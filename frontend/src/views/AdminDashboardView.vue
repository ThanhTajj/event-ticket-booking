<template>
  <section class="dashboard">
    <h1>Tổng quan</h1>
    <p>Chào mừng đến trang quản trị. Bạn có thể tạo và quản lý sự kiện vừa tạo trong phiên làm việc này.</p>
    <p>Hệ thống chưa cung cấp số liệu tổng quan hoặc danh sách đầy đủ sự kiện cho quản trị viên.</p>
    <RouterLink class="button" :to="{ name: 'admin-events' }">Quản lý sự kiện</RouterLink>
  </section>
</template>

<style scoped>
.dashboard { max-width: 720px; padding: var(--space-6); background: var(--color-surface); border: 1px solid var(--color-border); border-radius: var(--radius-md); }
.dashboard p { margin: var(--space-4) 0; }
</style>
