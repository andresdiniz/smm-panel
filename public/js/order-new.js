(function(){
  const form    = document.getElementById('orderForm');
  if (!form) return;

  const sel     = document.getElementById('serviceSelect');
  const qty     = document.getElementById('qtyInput');
  const hint    = document.getElementById('qtyHint');
  const box     = document.getElementById('pricePreview');
  const price   = document.getElementById('priceValue');
  const detail  = document.getElementById('serviceDetail');
  const sdMin   = document.getElementById('sdMin');
  const sdMax   = document.getElementById('sdMax');
  const sdPrice = document.getElementById('sdPrice');
  const sdDesc  = document.getElementById('sdDesc');
  const search  = document.getElementById('svcSearch');
  const chips   = document.getElementById('svcChips');
  const countEl = document.getElementById('svcCount');
  const warnQty = document.getElementById('warnQty');
  const warnBal = document.getElementById('warnBalance');
  const submit  = document.getElementById('orderSubmit');
  const balance = parseInt(form.dataset.balance || '0', 10);

  const PLATFORMS = [
    ['Instagram','instagram'], ['TikTok','tiktok'], ['YouTube','youtube'],
    ['Facebook','facebook'], ['X / Twitter','twitter'], ['Telegram','telegram'],
    ['Kwai','kwai'], ['Spotify','spotify'], ['Threads','threads'],
    ['LinkedIn','linkedin'], ['Twitch','twitch'], ['Discord','discord'],
    ['WhatsApp','whatsapp'], ['Kick','kick'], ['Pinterest','pinterest'],
    ['SoundCloud','soundcloud']
  ];

  function fmt(n){ return parseInt(n, 10).toLocaleString('pt-BR'); }
  function money(cents){ return 'R$ ' + (cents / 100).toLocaleString('pt-BR', {minimumFractionDigits: 2}); }
  function norm(s){ return String(s || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase(); }

  function platformOf(s){
    const t = norm(s.cat + ' ' + s.name);
    for (let i = 0; i < PLATFORMS.length; i++) {
      if (t.indexOf(PLATFORMS[i][1]) !== -1) return PLATFORMS[i][0];
    }
    if (/\bx\b/.test(t)) return 'X / Twitter';
    return 'Outros';
  }

  const all = [];
  sel.querySelectorAll('optgroup').forEach(function(g){
    g.querySelectorAll('option').forEach(function(o){
      const s = {
        id: o.value, name: o.textContent.trim(), cat: g.label,
        min: o.dataset.min, max: o.dataset.max, price: o.dataset.price,
        desc: o.dataset.desc || ''
      };
      s.platform = platformOf(s);
      all.push(s);
    });
  });

  let activePlatform = '';

  function renderChips(){
    const present = {};
    all.forEach(function(s){ present[s.platform] = true; });
    const order = PLATFORMS.map(function(p){ return p[0]; }).concat(['Outros']);
    const names = order.filter(function(n, i){ return present[n] && order.indexOf(n) === i; });
    chips.innerHTML = '';
    if (names.length < 2) return;
    ['Todos'].concat(names).forEach(function(n){
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'on-chip' + (((n === 'Todos' && !activePlatform) || n === activePlatform) ? ' is-active' : '');
      b.textContent = n;
      b.addEventListener('click', function(){
        activePlatform = (n === 'Todos') ? '' : n;
        renderChips();
        rebuild();
      });
      chips.appendChild(b);
    });
  }

  function rebuild(){
    const cur = sel.value;
    const q = norm(search.value.trim());
    const list = all.filter(function(s){
      return (!activePlatform || s.platform === activePlatform) &&
             (!q || norm(s.name + ' ' + s.cat + ' ' + s.id).indexOf(q) !== -1);
    });

    sel.innerHTML = '';
    const ph = document.createElement('option');
    ph.value = '';
    ph.textContent = list.length ? 'Selecione um servi\u00e7o...' : 'Nenhum servi\u00e7o encontrado';
    sel.appendChild(ph);

    const groups = {};
    list.forEach(function(s){
      if (!groups[s.cat]) {
        const g = document.createElement('optgroup');
        g.label = s.cat;
        groups[s.cat] = g;
        sel.appendChild(g);
      }
      const o = document.createElement('option');
      o.value = s.id;
      o.textContent = s.name;
      o.dataset.min = s.min;
      o.dataset.max = s.max;
      o.dataset.price = s.price;
      o.dataset.desc = s.desc;
      groups[s.cat].appendChild(o);
    });

    sel.value = list.some(function(s){ return s.id === cur; }) ? cur : '';
    countEl.textContent = list.length + (list.length === 1 ? ' servi\u00e7o' : ' servi\u00e7os');
    update();
  }

  function update(){
    const opt = sel.options[sel.selectedIndex];
    const min = parseInt(opt.dataset.min   || 0, 10);
    const max = parseInt(opt.dataset.max   || 0, 10);
    const ppt = parseInt(opt.dataset.price || 0, 10);

    if (!min) {
      detail.classList.remove('is-visible');
      box.classList.remove('is-visible');
      warnQty.classList.remove('is-visible');
      warnBal.classList.remove('is-visible');
      sdDesc.hidden = true;
      submit.disabled = false;
      return;
    }

    qty.min = min; qty.max = max;
    if (!qty.value || parseInt(qty.value, 10) < min) qty.value = min;
    const q = parseInt(qty.value || 0, 10);
    hint.textContent = 'M\u00edn: ' + fmt(min) + '  \u00b7  M\u00e1x: ' + fmt(max);

    sdMin.textContent   = fmt(min);
    sdMax.textContent   = fmt(max);
    sdPrice.textContent = money(ppt);
    detail.classList.add('is-visible');

    const text = opt.dataset.desc || '';
    sdDesc.textContent = text;
    sdDesc.hidden = !text;

    const cents = Math.ceil(ppt * (q || min) / 1000);
    price.textContent = money(cents);
    box.classList.add('is-visible');

    const outOfRange = q < min || q > max;
    warnQty.textContent = 'Quantidade fora do intervalo: m\u00ednimo ' + fmt(min) + ', m\u00e1ximo ' + fmt(max) + '.';
    warnQty.classList.toggle('is-visible', outOfRange);

    const insufficient = cents > balance;
    warnBal.classList.toggle('is-visible', insufficient);

    submit.disabled = outOfRange || insufficient;
  }

  sel.addEventListener('change', update);
  qty.addEventListener('input',  update);
  search.addEventListener('input', rebuild);

  renderChips();
  rebuild();

  // Pre-selecao via /order/new?service=ID (vindo do catalogo); ID inexistente e ignorado.
  const preselect = new URLSearchParams(window.location.search).get('service');
  if (preselect && all.some(function(s){ return s.id === preselect; })) {
    sel.value = preselect;
    update();
  }
})();
