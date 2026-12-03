/*
 * Aviso del demo público en el visor (DEMO_PUBLICO, docs/DEMO_PUBLICO.md). El visor no es una página de Inertia, así
 * que pregunta a /demo/estado; fuera del demo responde {activo: false} y aquí no se pinta nada. Es una franja
 * pequeña abajo a la izquierda, con el enlace a los créditos de las imágenes; se puede cerrar por la sesión del
 * navegador. Se arma con nodos de texto (sin innerHTML).
 */
(function () {
  'use strict';

  var KEY = 'exclie.demo-aviso.cerrado';
  try {
    if (window.sessionStorage && window.sessionStorage.getItem(KEY) === '1') {
      return;
    }
  } catch (e) {
    /* sin almacenamiento: se muestra igual */
  }

  function el(tag, style, text) {
    var n = document.createElement(tag);
    Object.assign(n.style, style || {});
    if (text) {
      n.appendChild(document.createTextNode(text));
    }
    return n;
  }

  function pintar(estado) {
    if (!estado || !estado.activo || document.getElementById('exclie-demo-aviso')) {
      return;
    }
    var caja = el('div', {
      position: 'fixed', left: '8px', bottom: '8px', zIndex: '2147483000', maxWidth: '420px',
      background: 'rgba(120, 53, 15, 0.92)', color: '#fffbeb', font: '12px/1.35 system-ui, sans-serif',
      padding: '6px 28px 6px 10px', borderRadius: '6px', boxShadow: '0 2px 8px rgba(0,0,0,.35)',
    });
    caja.id = 'exclie-demo-aviso';
    caja.setAttribute('role', 'note');
    var texto = 'Demostración pública: datos e imágenes ficticios o de colecciones públicas. Lo que agregues lo ven otros visitantes y se borra '
      + (estado.proxima_texto ? estado.proxima_texto : 'en cada limpieza') + '. ';
    caja.appendChild(document.createTextNode(texto));
    var a = el('a', { color: '#fde68a', textDecoration: 'underline' }, 'Créditos de las imágenes');
    a.href = estado.creditos_url || '/creditos-imagenes';
    a.target = '_blank';
    a.rel = 'noopener';
    caja.appendChild(a);
    var cerrar = el('button', {
      position: 'absolute', right: '4px', top: '2px', background: 'transparent', border: '0', color: '#fffbeb',
      cursor: 'pointer', fontSize: '15px', lineHeight: '1', padding: '2px 4px',
    }, '×');
    cerrar.type = 'button';
    cerrar.setAttribute('aria-label', 'Cerrar el aviso de demostración');
    cerrar.addEventListener('click', function () {
      caja.remove();
      try {
        window.sessionStorage.setItem(KEY, '1');
      } catch (e) {
        /* nada */
      }
    });
    caja.appendChild(cerrar);
    document.body.appendChild(caja);
  }

  function pedir() {
    fetch('/demo/estado', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(pintar)
      .catch(function () { /* sin aviso si no responde */ });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', pedir);
  } else {
    pedir();
  }
})();
