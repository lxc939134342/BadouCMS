(function ($, window, document) {
  'use strict';
  var root = document.getElementById('admin-notifications');
  if (!root || !$) return;
  var trigger = root.querySelector('.admin-notifications-trigger');
  var card = root.querySelector('.admin-notifications-card');
  var list = root.querySelector('.admin-notifications-list');
  var badge = root.querySelector('.admin-notifications-badge');
  var previousCount = null;
  var previousIds = {};
  var timer = null;
  var busy = false;
  var endpoint = root.dataset.url || '/index/notifications';

  function formatTime(value) {
    value = Number(value) || 0;
    if (!value) return '';
    var seconds = Math.max(0, Math.floor(Date.now() / 1000) - value);
    if (seconds < 60) return '刚刚';
    if (seconds < 3600) return Math.floor(seconds / 60) + ' 分钟前';
    if (seconds < 86400) return Math.floor(seconds / 3600) + ' 小时前';
    return new Date(value * 1000).toLocaleString();
  }

  function render(items, count) {
    count = Math.max(0, Number(count) || 0);
    badge.textContent = count > 99 ? '99+' : String(count);
    badge.hidden = count === 0;
    while (list.firstChild) list.removeChild(list.firstChild);
    if (!items.length) {
      var empty = document.createElement('div');
      empty.className = 'admin-notifications-empty';
      empty.textContent = '暂无待办';
      list.appendChild(empty);
      return;
    }
    items.forEach(function (item) {
      var button = document.createElement('button');
      button.type = 'button';
      button.className = 'admin-notification-item';
      button.setAttribute('role', 'listitem');
      button.dataset.url = String(item.url || '');
      button.dataset.title = String(item.title || '待办事项');
      button.dataset.id = String(item.id || '');
      button.dataset.menu = String(item.menu || '');
      var top = document.createElement('span');
      top.className = 'admin-notification-item-top';
      var title = document.createElement('span');
      title.className = 'admin-notification-title';
      title.textContent = String(item.title || '待办事项');
      top.appendChild(title);
      button.appendChild(top);
      if (item.content) {
        var content = document.createElement('span');
        content.className = 'admin-notification-content';
        content.textContent = String(item.content);
        button.appendChild(content);
      }
      var details = [item.source, formatTime(item.time)].filter(Boolean);
      if (details.length) {
        var meta = document.createElement('span');
        meta.className = 'admin-notification-meta';
        meta.textContent = details.join(' · ');
        button.appendChild(meta);
      }
      list.appendChild(button);
    });
  }

  function refresh() {
    if (busy) return;
    busy = true;
    $.ajax({url: endpoint, type: 'get', dataType: 'json', loading: false})
      .done(function (response) {
        var data = response && response.data ? response.data : response;
        if (!data || !Array.isArray(data.items)) return;
        var count = Number(data.count) || 0;
        render(data.items, count);
        var hasNewItem = previousCount === null && count > 0;
        data.items.forEach(function (item) {
          if (previousIds[String(item.id || '')] !== true) hasNewItem = hasNewItem || previousCount !== null;
        });
        if (count > 0 && (hasNewItem || count > previousCount)) {
          root.classList.remove('is-flashing');
          void trigger.offsetWidth;
          root.classList.add('is-flashing');
          window.setTimeout(function () { root.classList.remove('is-flashing'); }, 3000);
        }
        previousCount = count;
        previousIds = {};
        data.items.forEach(function (item) { previousIds[String(item.id || '')] = true; });
      })
      .always(function () { busy = false; });
  }

  trigger.addEventListener('click', function (event) {
    event.preventDefault();
    event.stopPropagation();
    var open = card.hidden;
    card.hidden = !open;
    trigger.setAttribute('aria-expanded', String(open));
    if (open) refresh();
  });
  root.addEventListener('click', function (event) {
    var item = event.target.closest('.admin-notification-item');
    if (!item) return;
    var url = item.dataset.url || '';
    if (!url) return;
    card.hidden = true;
    trigger.setAttribute('aria-expanded', 'false');
    var target = new URL(url, window.location.origin);
    function menuUrl(value) {
      return new URL(value, /^https?:\/\//i.test(value) || value.charAt(0) === '/' ? window.location.origin : Config.app_url.replace(/\/$/, '') + '/');
    }
    function menuPath(value) {
      return value.pathname.replace(/\.html$/i, '').replace(/\/$/, '').replace(/\/index$/i, '');
    }
    var menuTarget = item.dataset.menu ? menuUrl(item.dataset.menu) : target;
    var $menu = $();
    var bestScore = -1;
    $('#sideMenu a[menu-type="1"][menu-url]').each(function () {
      var candidate = menuUrl($(this).attr('menu-url'));
      if (candidate.origin !== menuTarget.origin || menuPath(candidate) !== menuPath(menuTarget)) return;
      var score = 0, matches = true;
      candidate.searchParams.forEach(function (value, key) {
        if (menuTarget.searchParams.get(key) !== value) matches = false;
        score++;
      });
      if (matches && score > bestScore) { $menu = $(this); bestScore = score; }
    });
    if (!$menu.length) {
      if (window.layui && layui.layer) layui.layer.msg('未找到对应菜单，请确认当前账号有访问权限');
      return;
    }
    var menuId = $menu.attr('menu-id');
    var tabbed = document.querySelector('#content .layui-tab[lay-filter="content"]');
    if (!tabbed) {
      $menu.trigger('click');
      layui.admin.jump(menuId, $menu.attr('menu-title'), target.href);
      return;
    }
    var frame = document.getElementById(menuId);
    // 使用菜单本身的 ID 和标题，消息编号只用于定位内容，不再作为 Tab 的 ID。
    layui.admin.jump(menuId, $menu.attr('menu-title'), target.href);
    $menu.trigger('click');
    if (frame && (target.search || target.hash || menuPath(target) !== menuPath(menuUrl($menu.attr('menu-url'))))) {
      var context = {url: target.href};
      var handled = false;
      try {
        handled = !frame.contentWindow.dispatchEvent(new frame.contentWindow.CustomEvent('badou:notification-open', {detail: context, cancelable: true}));
      } catch (e) { handled = false; }
      if (!handled) frame.src = target.href;
    }

  });
  document.addEventListener('click', function (event) {
    if (!root.contains(event.target) && !card.hidden) {
      card.hidden = true;
      trigger.setAttribute('aria-expanded', 'false');
    }
  });
  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && !card.hidden) {
      card.hidden = true;
      trigger.setAttribute('aria-expanded', 'false');
      trigger.focus();
    }
  });
  // 插件处理待办后可主动刷新顶栏，无需等待下一次轮询。
  window.BadouNotifications = { refresh: refresh };
  refresh();
  timer = window.setInterval(refresh, 30000);
  window.addEventListener('beforeunload', function () { if (timer) window.clearInterval(timer); });
})(window.jQuery, window, document);
