(function () {
  document.querySelectorAll('[data-toggle-password]').forEach(function (btn) {
    var input = btn.parentElement.querySelector('input');
    if (!input) return;
    btn.addEventListener('click', function () {
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.textContent = show ? 'Ocultar' : 'Mostrar';
      btn.setAttribute('aria-label', show ? 'Ocultar senha' : 'Mostrar senha');
    });
  });

  var first = document.querySelector('[data-pwd="first"]');
  var second = document.querySelector('[data-pwd="second"]');
  var hint = document.getElementById('pwdHint');
  var match = document.getElementById('pwdMatch');
  if (!first || !hint) return;

  function score(v) {
    var s = 0;
    if (v.length >= 8) s++;
    if (v.length >= 12) s++;
    if (/[a-z]/.test(v) && /[A-Z]/.test(v)) s++;
    if (/\d/.test(v)) s++;
    if (/[^A-Za-z0-9]/.test(v)) s++;
    return s;
  }

  function updateHint() {
    var v = first.value;
    hint.className = 'field-hint';
    if (!v) {
      hint.textContent = 'Use ao menos 8 caracteres.';
    } else if (v.length < 8) {
      var missing = 8 - v.length;
      hint.textContent = 'Faltam ' + missing + (missing === 1 ? ' caractere.' : ' caracteres.');
      hint.classList.add('is-weak');
    } else {
      var s = score(v);
      if (s <= 2) {
        hint.textContent = 'Senha aceita, mas pode ser mais forte (misture letras, n\u00fameros e s\u00edmbolos).';
        hint.classList.add('is-ok');
      } else {
        hint.textContent = 'Boa senha.';
        hint.classList.add('is-strong');
      }
    }
  }

  function updateMatch() {
    if (!second || !match) return;
    match.hidden = !second.value || second.value === first.value;
  }

  first.addEventListener('input', function () { updateHint(); updateMatch(); });
  if (second) second.addEventListener('input', updateMatch);
  updateHint();
})();
