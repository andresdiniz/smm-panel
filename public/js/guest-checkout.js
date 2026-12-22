(function () {
  const service = document.getElementById('guestService');
  const quantity = document.getElementById('guestQuantity');
  if (!service || !quantity) return;
  const details = document.getElementById('guestDetails');
  const total = document.getElementById('guestTotal');
  const hint = document.getElementById('guestQuantityHint');
  const money = value => 'R$ ' + (value / 100).toLocaleString('pt-BR', {minimumFractionDigits: 2});
  const number = value => Number(value).toLocaleString('pt-BR');
  function update() {
    const option = service.options[service.selectedIndex];
    const min = Number(option?.dataset.min || 0), max = Number(option?.dataset.max || 0), price = Number(option?.dataset.price || 0);
    if (!min) { details.hidden = true; total.hidden = true; hint.textContent = 'Selecione um serviço para ver os limites.'; return; }
    quantity.min = min; quantity.max = max;
    if (!quantity.value || Number(quantity.value) < min) quantity.value = min;
    const qty = Number(quantity.value || min);
    document.getElementById('guestMin').textContent = number(min);
    document.getElementById('guestMax').textContent = number(max);
    document.getElementById('guestPrice').textContent = money(price);
    const orderValue = Math.ceil(price * qty / 1000);
    let pixValue = orderValue;
    while (pixValue - Math.ceil(pixValue * 0.0099) < orderValue) pixValue++;
    document.getElementById('guestTotalValue').textContent = money(pixValue);
    document.getElementById('guestFee').textContent = pixValue > orderValue ? `Serviço ${money(orderValue)} + tarifa Pix ${money(pixValue - orderValue)}.` : 'Inclui a tarifa de processamento.';
    hint.textContent = qty < min || qty > max ? `A quantidade precisa ficar entre ${number(min)} e ${number(max)}.` : `Mínimo ${number(min)} · máximo ${number(max)}.`;
    details.hidden = false; total.hidden = false;
  }
  service.addEventListener('change', update); quantity.addEventListener('input', update); update();
}());
