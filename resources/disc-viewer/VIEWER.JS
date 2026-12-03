/* Visor del disco DICOM. Sin dependencias ni red: funciona abierto desde el disco (file://).
   Lee window.DISC (DATA.JS): paciente, estudios, series e imágenes ya renderizadas en baja (JPEG) y en
   resolución completa (PNG sin pérdida, matriz original), e informes en PDF. */
(function () {
  'use strict';
  var D = window.DISC || { studies: [], patient: {} };
  var $ = function (id) { return document.getElementById(id); };
  var state = { series: null, index: 0, res: 'full', scale: 1, x: 0, y: 0, bright: 100, contrast: 100, invert: false };

  function text(el, s) { el.textContent = s == null ? '' : String(s); }

  text($('patient-name'), D.patient.name || 'Paciente');
  text($('patient-meta'), [D.patient.id ? 'Expediente ' + D.patient.id : '', D.patient.birth ? 'Nacimiento ' + D.patient.birth : ''].filter(Boolean).join(' · '));
  text($('institution'), D.institution || '');
  text($('generated'), D.generated ? 'Disco generado el ' + D.generated : '');
  document.title = (D.patient.name ? D.patient.name + ' · ' : '') + 'Visor de estudios';

  // Lista de estudios, series e informes.
  var side = $('side');
  var buttons = [];
  (D.studies || []).forEach(function (st) {
    var box = document.createElement('div');
    box.className = 'study';
    var h = document.createElement('h2');
    text(h, (st.date || 'Sin fecha') + (st.modalities && st.modalities.length ? ' · ' + st.modalities.join(', ') : ''));
    var small = document.createElement('small');
    text(small, st.description || 'Estudio');
    h.appendChild(small);
    box.appendChild(h);
    (st.series || []).forEach(function (se) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'series';
      var im = document.createElement('img');
      im.alt = '';
      im.src = se.images[Math.floor(se.images.length / 2)].thumb;
      var label = document.createElement('span');
      text(label, (se.modality ? se.modality + ' · ' : '') + (se.description || 'Serie ' + se.number) + ' (' + se.images.length + ')');
      b.appendChild(im);
      b.appendChild(label);
      b.addEventListener('click', function () { openSeries(se, b); });
      box.appendChild(b);
      buttons.push({ se: se, b: b });
    });
    if (st.reports && st.reports.length) box.appendChild(reportList(st.reports));
    side.appendChild(box);
  });
  if (D.loose_reports && D.loose_reports.length) {
    var extra = document.createElement('div');
    extra.className = 'study';
    var h2 = document.createElement('h2');
    text(h2, 'Informes');
    extra.appendChild(h2);
    extra.appendChild(reportList(D.loose_reports));
    side.appendChild(extra);
  }

  function reportList(list) {
    var div = document.createElement('div');
    div.className = 'reports';
    list.forEach(function (r) {
      var a = document.createElement('a');
      a.href = r.file;
      a.target = '_blank';
      text(a, r.title || 'Informe');
      div.appendChild(a);
    });
    return div;
  }

  var img = $('image');
  var vp = $('viewport');

  function openSeries(se, btn) {
    buttons.forEach(function (x) { x.b.classList.toggle('on', x.b === btn); });
    state.series = se;
    state.index = Math.floor(se.images.length / 2);
    var strip = $('strip');
    strip.innerHTML = '';
    se.images.forEach(function (im, i) {
      var t = document.createElement('img');
      t.alt = 'Imagen ' + (i + 1);
      t.loading = 'lazy';
      t.src = im.thumb;
      t.addEventListener('click', function () { show(i, false); });
      strip.appendChild(t);
    });
    show(state.index, true);
  }

  function show(i, refit) {
    var se = state.series;
    if (!se) return;
    state.index = Math.max(0, Math.min(se.images.length - 1, i));
    var cur = se.images[state.index];
    $('empty').style.display = 'none';
    img.onload = function () { if (refit) fit(); else apply(); };
    img.src = state.res === 'full' ? cur.full : cur.thumb;
    var thumbs = $('strip').children;
    for (var k = 0; k < thumbs.length; k++) thumbs[k].classList.toggle('on', k === state.index);
    if (thumbs[state.index] && thumbs[state.index].scrollIntoView) thumbs[state.index].scrollIntoView({ block: 'nearest', inline: 'nearest' });
    text($('caption'), (se.description || 'Serie ' + se.number) + ' · imagen ' + (state.index + 1) + ' de ' + se.images.length +
      (cur.frames > 1 ? ' · ' + cur.frames + ' cuadros (se muestra el primero)' : '') +
      ' · ' + (state.res === 'full' ? 'resolución completa' : 'baja resolución'));
  }

  function fit() {
    if (!img.naturalWidth) return;
    var s = Math.min(vp.clientWidth / img.naturalWidth, vp.clientHeight / img.naturalHeight);
    state.scale = s > 0 ? s : 1;
    state.x = (vp.clientWidth - img.naturalWidth * state.scale) / 2;
    state.y = (vp.clientHeight - img.naturalHeight * state.scale) / 2;
    apply();
  }

  function zoom(f, cx, cy) {
    cx = cx == null ? vp.clientWidth / 2 : cx;
    cy = cy == null ? vp.clientHeight / 2 : cy;
    var ns = Math.max(0.05, Math.min(20, state.scale * f));
    state.x = cx - (cx - state.x) * (ns / state.scale);
    state.y = cy - (cy - state.y) * (ns / state.scale);
    state.scale = ns;
    apply();
  }

  function apply() {
    img.style.transform = 'translate(' + state.x + 'px,' + state.y + 'px) scale(' + state.scale + ')';
    img.style.filter = 'brightness(' + state.bright + '%) contrast(' + state.contrast + '%)' + (state.invert ? ' invert(1)' : '');
    // En la ventana reducida la imagen se suaviza; acercada se ven los pixeles reales.
    img.style.imageRendering = state.scale >= 2 ? 'pixelated' : 'auto';
  }

  function setRes(r) {
    state.res = r;
    $('res-low').classList.toggle('on', r === 'low');
    $('res-full').classList.toggle('on', r === 'full');
    var w = img.naturalWidth;
    show(state.index, false);
    // Misma escala aparente al cambiar de resolución.
    img.onload = function () { if (w && img.naturalWidth) state.scale = state.scale * w / img.naturalWidth; apply(); };
  }

  $('res-low').addEventListener('click', function () { setRes('low'); });
  $('res-full').addEventListener('click', function () { setRes('full'); });
  $('fit').addEventListener('click', fit);
  $('one').addEventListener('click', function () { state.scale = 1; state.x = 0; state.y = 0; apply(); });
  $('zoom-in').addEventListener('click', function () { zoom(1.25); });
  $('zoom-out').addEventListener('click', function () { zoom(0.8); });
  $('bright').addEventListener('input', function (e) { state.bright = +e.target.value; apply(); });
  $('contrast').addEventListener('input', function (e) { state.contrast = +e.target.value; apply(); });
  $('invert').addEventListener('click', function () { state.invert = !state.invert; this.classList.toggle('on', state.invert); apply(); });
  $('reset').addEventListener('click', function () {
    state.bright = 100; state.contrast = 100; state.invert = false;
    $('bright').value = 100; $('contrast').value = 100; $('invert').classList.remove('on');
    fit();
  });

  vp.addEventListener('wheel', function (e) {
    if (!state.series) return;
    e.preventDefault();
    var r = vp.getBoundingClientRect();
    if (e.ctrlKey || e.metaKey) zoom(e.deltaY < 0 ? 1.15 : 0.87, e.clientX - r.left, e.clientY - r.top);
    else show(state.index + (e.deltaY > 0 ? 1 : -1), false);
  }, { passive: false });

  var drag = null;
  vp.addEventListener('pointerdown', function (e) { drag = { x: e.clientX, y: e.clientY }; vp.classList.add('drag'); vp.setPointerCapture(e.pointerId); });
  vp.addEventListener('pointermove', function (e) {
    if (!drag) return;
    state.x += e.clientX - drag.x; state.y += e.clientY - drag.y;
    drag = { x: e.clientX, y: e.clientY };
    apply();
  });
  vp.addEventListener('pointerup', function () { drag = null; vp.classList.remove('drag'); });

  document.addEventListener('keydown', function (e) {
    if (!state.series || e.target.tagName === 'INPUT') return;
    var k = e.key;
    if (k === 'ArrowDown' || k === 'ArrowRight' || k === 'PageDown') show(state.index + 1, false);
    else if (k === 'ArrowUp' || k === 'ArrowLeft' || k === 'PageUp') show(state.index - 1, false);
    else if (k === 'Home') show(0, false);
    else if (k === 'End') show(state.series.images.length - 1, false);
    else if (k === '+' || k === '=') zoom(1.25);
    else if (k === '-') zoom(0.8);
    else if (k === 'f' || k === 'F') fit();
    else if (k === '1') { state.scale = 1; apply(); }
    else if (k === 'i' || k === 'I') $('invert').click();
    else if (k === 'r' || k === 'R') $('reset').click();
    else return;
    e.preventDefault();
  });
  window.addEventListener('resize', function () { if (state.series) fit(); });

  if (buttons.length) openSeries(buttons[0].se, buttons[0].b);
})();
