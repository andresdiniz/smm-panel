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
    // Preenche o m\u00ednimo s\u00f3 quando o campo est\u00e1 vazio; n\u00e3o reescreve o que a pessoa est\u00e1 digitando.
    if (!qty.value) qty.value = min;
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

  // Ao sair do campo, ajusta para o limite mais pr\u00f3ximo e avisa a pessoa.
  qty.addEventListener('change', function(){
    const opt = sel.options[sel.selectedIndex];
    const min = parseInt(opt.dataset.min || 0, 10);
    const max = parseInt(opt.dataset.max || 0, 10);
    if (!min) return;
    const q = parseInt(qty.value || 0, 10);
    if (q >= min && q <= max) return;
    const tooLow = q < min;
    qty.value = tooLow ? min : max;
    update();
    hint.textContent = 'Quantidade ajustada para o ' + (tooLow ? 'm\u00ednimo' : 'm\u00e1ximo') + ' do servi\u00e7o (' + fmt(qty.value) + '). ' + hint.textContent;
  });

  renderChips();
  rebuild();

  // Pre-selecao via /order/new?service=ID (vindo do catalogo); ID inexistente e ignorado.
  const preselect = new URLSearchParams(window.location.search).get('service');
  if (preselect && all.some(function(s){ return s.id === preselect; })) {
    sel.value = preselect;
    update();
  }
})();
