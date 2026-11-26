// 导航高亮 + 平滑滚动（地图 iframe 已用 loading=lazy 原生懒加载）
(function () {
  var path = window.location.pathname;
  var links = document.querySelectorAll('#main-nav a');
  links.forEach(function (a) {
    try {
      var u = new URL(a.href, window.location.origin);
      if (u.pathname.replace(/\/$/, '') === path.replace(/\/$/, '') && path !== '/') {
        a.style.color = '#2563eb';
        a.style.fontWeight = '600';
      }
    } catch (e) {}
  });
})();
