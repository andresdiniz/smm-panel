(function () {
  const shell = document.querySelector('[data-status-url]');
  const copy = document.getElementById('guestCopyPix');
  const code = document.getElementById('guestPixCode');
  const status = document.getElementById('guestPixStatus');
  if (copy && code) copy.addEventListener('click', async () => { await navigator.clipboard.writeText(code.value); copy.textContent = 'Copiado!'; setTimeout(() => copy.textContent = 'Copiar', 1800); });
  if (!shell || !status) return;
  const check = async () => { try { const response = await fetch(shell.dataset.statusUrl, {headers: {'Accept': 'application/json'}, cache: 'no-store'}); const data = await response.json(); if (data.status === 'approved') status.textContent = data.orderId ? 'Pagamento confirmado. Seu pedido já foi enviado para processamento.' : 'Pagamento confirmado. Estamos preparando seu pedido agora.'; } catch (_) {} };
  check(); setInterval(check, 10000);
}());
