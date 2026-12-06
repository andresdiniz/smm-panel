(function () {
  const tabs = document.querySelectorAll('[data-filter]');
  if (!tabs.length) return;

  const rows = document.querySelectorAll('[data-kind]');
  const empty = document.getElementById('finNoResults');

  tabs.forEach(function (tab) {
    tab.addEventListener('click', function () {
      const filter = tab.dataset.filter;
      let visible = 0;

      tabs.forEach(function (other) {
        const on = other === tab;
        other.classList.toggle('is-active', on);
        other.setAttribute('aria-pressed', String(on));
      });

      rows.forEach(function (row) {
        const show = filter === 'all' || row.dataset.kind === filter;
        row.hidden = !show;
        if (show) visible++;
      });

      if (empty) empty.hidden = visible > 0;
    });
  });
})();
