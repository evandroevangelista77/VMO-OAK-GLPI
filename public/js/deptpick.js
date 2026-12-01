/* Lista suspensa de departamentos do VMO: junta os itens escolhidos + o texto "Outro" no campo oculto que é enviado. */
(function () {
  function sync(box) {
    var sel = box.querySelector('.vmo-dept-sel');
    var other = box.querySelector('.vmo-dept-other');
    var hidden = box.querySelector('input[type=hidden]');
    var multi = box.getAttribute('data-multi') === '1';
    var picked = Array.prototype.filter.call(sel.options, function (o) { return o.selected && o.value; })
      .map(function (o) { return o.value; });
    if (multi) {
      var extra = other.value.split(',').map(function (s) { return s.trim(); }).filter(Boolean);
      hidden.value = picked.concat(extra).join(', ');
    } else {
      var isOther = picked[0] === '__other';
      other.style.display = isOther ? '' : 'none';
      if (sel.required) { other.required = isOther; }
      hidden.value = isOther ? other.value.trim() : (picked[0] || '');
    }
  }
  function init(root) {
    (root || document).querySelectorAll('.vmo-dept:not([data-ok])').forEach(function (box) {
      box.setAttribute('data-ok', '1');
      var sel = box.querySelector('.vmo-dept-sel');
      var other = box.querySelector('.vmo-dept-other');
      sel.addEventListener('change', function () {
        sync(box);
        if (box.getAttribute('data-multi') !== '1' && sel.value === '__other') { other.focus(); }
      });
      other.addEventListener('input', function () { sync(box); });
      if (box.getAttribute('data-multi') === '1' && window.jQuery && jQuery.fn.select2 && !sel.disabled) {
        jQuery(sel).select2({ width: '100%', placeholder: 'Escolha os departamentos' }).on('change', function () { sync(box); });
      }
    });
  }
  function initPlain() {
    if (!(window.jQuery && jQuery.fn.select2)) { return; }
    document.querySelectorAll('select.vmo-s2:not([data-ok])').forEach(function (sel) {
      sel.setAttribute('data-ok', '1');
      if (!sel.disabled && !sel.closest('fieldset[disabled]')) {
        jQuery(sel).select2({ width: '100%', placeholder: sel.getAttribute('data-ph') || 'Escolha', closeOnSelect: false });
      }
    });
  }
  document.addEventListener('submit', function (ev) {
    ev.target.querySelectorAll && ev.target.querySelectorAll('.vmo-dept').forEach(sync);
  }, true);
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { init(); initPlain(); });
  } else {
    init(); initPlain();
  }
  window.vmoDeptInit = init;
})();
