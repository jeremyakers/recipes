window.setupRecipeScale = function (rows, parseAmount) {
   const panel = document.getElementById('batch-scale');
   const base = document.getElementById('batch-base');
   const target = document.getElementById('batch-target');
   const status = document.getElementById('batch-status');
   const results = document.getElementById('batch-results');
   const list = document.getElementById('batch-rows');
   const apply = document.getElementById('batch-apply');
   let preview = [];

   // Keep common kitchen fractions exact; never round a fractional egg to a whole one.
   function format(value) {
      for (const denominator of [1, 2, 3, 4, 6, 8, 12, 16]) {
         const numerator = Math.round(value * denominator);
         if (!numerator || Math.abs(numerator / denominator - value) > 1e-8) continue;
         const whole = Math.floor(numerator / denominator);
         const remainder = numerator % denominator;
         if (!remainder) return String(whole);
         return `${whole ? whole + ' ' : ''}${remainder}/${denominator}`;
      }
      return String(Number(value.toPrecision(6)));
   }

   function measured() {
      const lines = [];
      for (const row of rows.children) {
         const name = row.querySelector('[data-ingredient-name]').value.trim();
         const amount = row.querySelector('[data-ingredient-amount]');
         const value = parseAmount(amount.value.trim());
         const unit = row.querySelector('[data-ingredient-unit]');
         if (name && unit.value && !amount.disabled && Number.isFinite(value) && value > 0)
            lines.push({name, amount, value, unit: unit.selectedOptions[0].text});
      }
      return lines;
   }

   function reset() {
      preview = [];
      results.hidden = true;
      status.textContent = '';
   }

   function populate() {
      if (!panel.open) return;
      const previous = base.value;
      reset();
      base.replaceChildren();
      for (const line of measured())
         base.add(new Option(`${line.name} · ${format(line.value)} ${line.unit}`, line.amount.name));
      if (Array.from(base.options).some(option => option.value === previous)) base.value = previous;
      if (!base.length) status.textContent = 'Enter an ingredient with an amount and unit first.';
   }

   panel.hidden = false;
   panel.addEventListener('toggle', populate);
   rows.addEventListener('input', populate);
   new MutationObserver(populate).observe(rows, {childList: true});
   base.addEventListener('change', reset);
   target.addEventListener('input', reset);
   target.addEventListener('keydown', event => {
      if (event.key === 'Enter') {
         event.preventDefault();
         document.getElementById('batch-preview').click();
      }
   });
   document.getElementById('batch-preview').addEventListener('click', () => {
      reset();
      const lines = measured();
      const anchor = lines.find(line => line.amount.name === base.value);
      const requested = parseAmount(target.value.trim());
      if (!anchor || !Number.isFinite(requested) || requested <= 0) {
         status.textContent = 'Choose a measured ingredient and enter a positive amount.';
         return;
      }
      const ratio = requested / anchor.value;
      list.replaceChildren();
      preview = lines.map(line => {
         const label = document.createElement('label');
         const box = document.createElement('input');
         box.type = 'checkbox';
         box.checked = true;
         const next = line === anchor ? target.value.trim() : format(line.value * ratio);
         label.append(box, `${line.name}: ${format(line.value)} → ${next} ${line.unit}`);
         list.append(label);
         return {...line, box, next};
      });
      status.textContent = `${format(ratio)} × the current amounts. Unmeasured ingredients stay unchanged.`;
      results.hidden = false;
   });
   apply.addEventListener('click', () => {
      const current = measured();
      if (current.length !== preview.length || preview.some((line, i) => line.amount !== current[i].amount ||
          line.value !== current[i].value || line.name !== current[i].name || line.unit !== current[i].unit)) {
         populate();
         status.textContent = 'The ingredients changed. Preview again.';
         return;
      }
      const selected = preview.filter(line => line.box.checked);
      if (!selected.length) {
         status.textContent = 'Select at least one ingredient.';
         return;
      }
      for (const line of selected) line.amount.value = line.next;
      selected[0].amount.dispatchEvent(new Event('input', {bubbles: true}));
      status.textContent = `${selected.length} ${selected.length === 1 ? 'amount' : 'amounts'} updated in the draft. Servings and instructions are unchanged.`;
   });
};
