'use strict';

(() => {
   const byId = (id) => document.getElementById(id);
   const preview = byId('ingredient-repair-preview');
   const token = preview.querySelector('[name="recipe_token"]').value;
   const status = byId('repair-status');
   const error = byId('repair-error');
   const rescan = byId('repair-rescan');
   const confident = byId('repair-confident');
   const review = byId('repair-review');
   const proposals = byId('repair-proposals');
   const unresolved = byId('repair-unresolved');
   const apply = byId('repair-apply');
   const help = byId('repair-selection-help');
   const selection = byId('repair-selected-count');
   const labels = {
      size: 'Package weight (oz)', serving_size: 'Serving size (g)', calories: 'Calories (kcal)', carbs: 'Carbs (g)',
      fat: 'Fat (g)', protein: 'Protein (g)', fiber: 'Fiber (g)', ounces_cup: 'Ounces per cup'
   };
   const numberFormat = new Intl.NumberFormat(undefined, { maximumSignificantDigits: 5 });
   let run;

   function count(number, noun) {
      return `${number} ${noun}${number === 1 ? '' : 's'}`;
   }

   function element(tag, text, className) {
      const el = document.createElement(tag);
      if (text) el.textContent = text;
      if (className) el.className = className;
      return el;
   }

   async function request(action, fields) {
      const response = await fetch('repair-api.php', {
         method: 'POST',
         headers: { 'Content-Type': 'application/json' },
         body: JSON.stringify({ action, recipe_token: token, ...fields })
      });
      const data = await response.json().catch(() => null);
      if (data?.error) throw new Error(data.error);
      if (!response.ok || !data) throw new Error('The repair service is unavailable.');
      return data;
   }

   function showError(message) {
      error.hidden = false;
      error.textContent = message;
   }

   function renderItem(item) {
      const row = element('li');
      const changes = Object.entries(item.changes);
      if (changes.length) {
         const label = element('label', '', 'repair-choice');
         const checkbox = element('input');
         checkbox.type = 'checkbox';
         checkbox.value = item.id;
         checkbox.checked = true;
         label.append(checkbox, element('span', item.name));
         row.append(label);
      } else {
         const link = element('a', item.name);
         link.href = `editingredient.php?ingredientid=${encodeURIComponent(item.id)}`;
         row.append(link);
      }
      const details = [item.source, item.fdcId && `USDA FoodData Central #${item.fdcId}`,
         `Used in ${count(item.recipes, 'recipe')}`].filter(Boolean);
      row.append(element('p', details.join(' · '), 'muted'));
      if (item.reason) row.append(element('p', item.reason));
      if (changes.length) {
         const values = element('ul', '', 'repair-values');
         for (const [key, value] of changes) {
            values.append(element('li', `${labels[key] ?? key}: ${numberFormat.format(value)}`));
         }
         row.append(values);
      }
      (changes.length ? proposals : unresolved).append(row);
   }

   function selectedInputs() {
      return [...proposals.querySelectorAll('input:checked')];
   }

   function updateSelection() {
      const selected = selectedInputs().length;
      const total = proposals.children.length;
      selection.textContent = `${selected} of ${total} selected`;
      apply.disabled = selected === 0;
      apply.textContent = selected === total ? 'Apply all confident changes' : 'Apply selected changes';
   }

   async function scan() {
      const moveFocus = document.activeElement === rescan;
      rescan.hidden = true;
      error.hidden = true;
      confident.hidden = true;
      review.hidden = true;
      proposals.replaceChildren();
      unresolved.replaceChildren();
      status.textContent = 'Starting preview…';
      if (moveFocus) status.focus();
      try {
         const start = await request('start', { job: preview.dataset.job });
         run = start.run;
         const scanned = `Scanned ${count(start.scanned, 'ingredient')}.`;
         status.textContent = `${scanned} Checking ${count(start.total, 'incomplete ingredient')}…`;
         let batch;
         do {
            batch = await request('next', { run });
            for (const item of batch.items) renderItem(item);
            status.textContent = `${scanned} Checked ${batch.processed} of ${start.total} incomplete ingredients…`;
         } while (!batch.done);
         const ready = proposals.children.length;
         const pending = unresolved.children.length;
         byId('repair-confident-count').textContent = ready;
         byId('repair-review-count').textContent = pending;
         status.textContent = ready || pending
            ? `${scanned} Preview ready: ${ready} with confident changes and ${pending} to review.`
            : `${scanned} No missing data found for these ingredients.`;
         apply.hidden = false;
         help.hidden = false;
         confident.hidden = ready === 0;
         review.hidden = pending === 0;
         if (ready) updateSelection();
      } catch (failure) {
         status.textContent = 'Preview could not be completed.';
         showError(failure.message);
         rescan.hidden = false;
      }
   }

   proposals.addEventListener('change', updateSelection);
   rescan.addEventListener('click', scan);
   apply.addEventListener('click', async () => {
      const checked = selectedInputs();
      if (!checked.length || apply.disabled) return;
      const inputs = proposals.querySelectorAll('input');
      apply.disabled = true;
      for (const input of inputs) input.disabled = true;
      error.hidden = true;
      status.textContent = 'Applying selected changes…';
      status.focus();
      try {
         const result = await request('apply', { run, ids: checked.map((input) => Number(input.value)) });
         status.textContent = `Updated ${count(result.updated, 'ingredient')} affecting ${count(result.recipes, 'recipe')}. Skipped: ${result.skipped}.`;
         apply.hidden = true;
         help.hidden = true;
         selection.textContent = '';
         rescan.hidden = false;
      } catch (failure) {
         status.textContent = 'Could not confirm the changes were saved.';
         showError(`${failure.message} Preview again before applying changes.`);
         rescan.hidden = false;
      }
   });

   scan();
})();
