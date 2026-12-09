(function () {
  document.querySelectorAll('.ver-clave').forEach(function (b) {
    var campo = document.getElementById(b.getAttribute('aria-controls'));
    b.addEventListener('click', function () {
      var ver = campo.type === 'password';
      campo.type = ver ? 'text' : 'password';
      b.setAttribute('aria-pressed', ver ? 'true' : 'false');
      b.querySelector('.visually-hidden').textContent = ver ? 'Ocultar contraseña' : 'Mostrar contraseña';
    });
  });

  var reglas = document.getElementById('reglas-clave');
  var clave = document.getElementById('clave');
  var clave2 = document.getElementById('clave2');
  if (reglas && clave) {
    var pruebas = {
      largo: function (v) { return v.length >= 8; },
      letra: function (v) { return /[A-Za-z]/.test(v); },
      numero: function (v) { return /\d/.test(v); }
    };
    clave.addEventListener('input', function () {
      reglas.querySelectorAll('li').forEach(function (li) {
        li.classList.toggle('cumple', pruebas[li.dataset.regla](clave.value));
      });
    });
  }

  var form = document.getElementById('form-cuenta') || document.getElementById('form-login');
  if (form) {
    form.addEventListener('submit', function (ev) {
      var btn = form.querySelector('button[type=submit]');
      if (btn.disabled) { ev.preventDefault(); return; }
      var vacio = Array.prototype.some.call(form.querySelectorAll('input[required]'), function (i) { return i.value.trim() === ''; });
      if (clave2 && clave && clave.value !== clave2.value) {
        clave2.classList.add('is-invalid');
        var f = clave2.parentNode.querySelector('.invalid-feedback');
        if (!f) { f = document.createElement('div'); f.className = 'invalid-feedback'; clave2.parentNode.appendChild(f); }
        f.textContent = 'Las contraseñas no coinciden.';
        ev.preventDefault(); clave2.focus(); return;
      }
      if (!vacio) { btn.disabled = true; }
    });
  }
})();
