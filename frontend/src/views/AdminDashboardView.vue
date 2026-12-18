<template>
  <section class="dashboard" aria-labelledby="admin-overview-title">
    <header class="dashboard-header">
      <p class="eyebrow">Khu vực quản trị</p>
      <h1 id="admin-overview-title">Tổng quan</h1>
      <p>Chọn chức năng quản trị để điều phối sự kiện, xử lý thanh toán trễ, theo dõi doanh thu và soát vé.</p>
    </header>

  </section>
</template>

<style scoped>
.dashboard { display: grid; gap: var(--space-5); max-width: 1020px; }
.dashboard-header {
  padding: var(--space-6);
  background: var(--color-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
}
.dashboard-header p:not(.eyebrow) { margin-top: var(--space-2); color: var(--color-text-muted); }
.shortcut-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
  gap: var(--space-4);
}
.shortcut-card {
  display: grid;
  gap: var(--space-2);
  padding: var(--space-5);
  background: var(--color-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  transition: border-color 140ms ease, transform 140ms ease;
}
.shortcut-card:hover {
  border-color: var(--color-primary);
  transform: translateY(-1px);
}
.shortcut-card strong { font-size: 1.05rem; color: var(--color-primary); }
.shortcut-card span { color: var(--color-text-muted); font-size: 0.92rem; line-height: 1.5; }
</style>
