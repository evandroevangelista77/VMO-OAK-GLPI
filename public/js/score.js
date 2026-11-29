/* Priorização do VMO: recalcula score, faixa, medidor e composição enquanto o usuário escolhe as notas. */
(function () {
  var panel = document.getElementById('vmo-score');
  if (!panel) { return; }
  var form = panel.closest('form');
  var bands = {};
  try { bands = JSON.parse(panel.getAttribute('data-bands') || '{}'); } catch (e) {}
  var fmt = function (n) { return (Math.round(n * 10) / 10).toString().replace('.', ','); };
  function band(s) { return s >= 70 ? 'Alta' : (s >= 40 ? 'Média' : 'Baixa'); }
  function color(s) { return s >= 70 ? '#22c55e' : (s >= 40 ? '#f59e0b' : '#ef4444'); }
  function calc() {
    var total = 0, complete = true;
    form.querySelectorAll('.vmo-sc-row').forEach(function (row) {
      var f = row.getAttribute('data-f');
      var first = row.querySelector('input[type=radio]');
      var w = first ? parseFloat(first.getAttribute('data-w')) || 0 : 0;
      var on = row.querySelector('input[type=radio]:checked');
      var nota = on ? parseInt(on.value, 10) : 0;
      var pts = nota / 5 * w;
      if (!on) { complete = false; } else { total += pts; }
      row.classList.toggle('vmo-sc-done', !!on);
      row.querySelector('.vmo-sc-pts').textContent = on ? fmt(pts) : '—';
      var seg = panel.querySelector('.vmo-sc-seg[data-f="' + f + '"]');
      if (seg) { seg.style.width = pts + '%'; }
      var leg = panel.querySelector('.vmo-sc-leg[data-f="' + f + '"]');
      if (leg) {
        leg.querySelector('.vmo-sc-pts').textContent = on ? fmt(pts) : '—';
        leg.querySelector('.nt').textContent = on ? 'nota ' + nota : 'sem nota';
      }
    });
    var waived = !!form.querySelector('.vmo-wv:checked');
    form.querySelectorAll('.vmo-wv').forEach(function (c) {
      c.closest('.vmo-wv-row').classList.toggle('on', c.checked);
      c.parentNode.querySelector('.vmo-wv-lbl').textContent = c.checked ? 'Sim' : 'Não';
    });
    var s = complete ? total : null;
    var v = s === null ? 0 : s;
    panel.style.setProperty('--sc', waived ? '#ef4444' : (s === null ? '#94a3b8' : color(s)));
    panel.querySelector('.vmo-gauge .val').setAttribute('stroke-dasharray', v + ' 100');
    panel.querySelector('.vmo-gauge .needle').style.transform = 'rotate(' + (v * 1.8 - 90) + 'deg)';
    panel.querySelector('.vmo-gauge-num b').textContent = s === null ? '—' : fmt(s);
    panel.querySelector('.vmo-sc-band').textContent = waived ? 'Bloqueada pela renúncia' : (s === null ? 'Notas incompletas' : 'Prioridade ' + band(s));
    panel.querySelector('.vmo-sc-hint').textContent = waived ? 'Uma resposta Sim no filtro de renúncia devolve a iniciativa.' : (s === null ? 'Preencha as cinco notas para calcular.' : (bands[band(s)] || ''));
    panel.querySelector('.vmo-sc-waived').hidden = !waived;
    panel.classList.toggle('waived', waived);
    panel.classList.toggle('empty', s === null);
  }
  form.addEventListener('change', function (e) {
    if (e.target.matches('.vmo-sc-row input, .vmo-wv')) { calc(); }
  });
  calc();
})();
