(function () {
   const rows = document.getElementById('ingredient-rows');
   const template = document.getElementById('ingredient-row-template');
   const add = document.getElementById('add-ingredient');
   const empty = document.getElementById('ingredient-empty');
   const estimateData = JSON.parse(document.getElementById('recipe-estimate-data').textContent);
   const ingredientsByName = new Map();
   estimateData.ingredients.forEach(ingredient => {
      const key = ingredient.name.toLowerCase();
      if (!ingredientsByName.has(key)) ingredientsByName.set(key, ingredient);
   });
   const units = new Map(estimateData.units.map(unit => [String(unit.id), unit]));
   let nextIndex = rows.children.length;

   function updateIngredient(row) {
      const name = row.querySelector('[data-ingredient-name]').value.trim();
      const isNew = name !== '' && !ingredientsByName.has(name.toLowerCase());
      const note = row.querySelector('[data-new-ingredient]');
      const fields = row.querySelector('[data-new-nutrition]');
      const message = isNew ? 'New name: added on Save if it is not already in your ingredients.' : '';
      if (note.textContent !== message) note.textContent = message;
      fields.hidden = fields.disabled = !isNew;
   }

   function prepareRow(row) {
      row.querySelector('[data-remove-ingredient]').hidden = false;
      updateIngredient(row);
   }

   Array.from(rows.children).forEach(prepareRow);
   add.hidden = false;
   add.addEventListener('click', function () {
      const row = template.content.firstElementChild.cloneNode(true);
      const index = String(nextIndex++);
      row.querySelectorAll('[name]').forEach(input => { input.name = input.name.replace('__index__', index); });
      rows.append(row);
      prepareRow(row);
      empty.hidden = true;
      row.querySelector('[data-ingredient-name]').focus();
      refreshEstimates();
   });
   rows.addEventListener('input', function (event) {
      if (event.target.matches('[data-ingredient-name]')) updateIngredient(event.target.closest('[data-ingredient-row]'));
      if (event.target.matches('[data-ingredient-name], [data-ingredient-amount], [data-ingredient-unit], [data-ingredient-nutrient]'))
         refreshEstimates();
   });
   rows.addEventListener('click', function (event) {
      const remove = event.target.closest('[data-remove-ingredient]');
      if (!remove) return;
      const row = remove.closest('[data-ingredient-row]');
      const neighbor = row.nextElementSibling || row.previousElementSibling;
      row.remove();
      empty.hidden = rows.children.length !== 0;
      (neighbor ? neighbor.querySelector('[data-ingredient-name]') : add).focus();
      refreshEstimates();
   });

   const gramsPerOunce = 28.3495231;
   const nutrients = ['calories', 'carbs', 'fat', 'protein', 'fiber'];
   const servingsInput = document.querySelector('[name=servings]');
   const estimatedValues = Array.from(document.querySelectorAll('[data-draft-nutrient]'));
   const draftStatus = document.getElementById('draft-estimate-status');
   const useDraft = document.getElementById('use-draft-estimates');
   const useSaved = document.getElementById('use-calculated-nutrition');
   const savedStatus = document.getElementById('saved-estimate-status');

   function decimal(value) {
      const text = String(value ?? '').trim();
      if (!/^[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?$/i.test(text)) return NaN;
      const number = Number(text);
      return Number.isFinite(number) ? number : NaN;
   }

   function ingredientAmount(text) {
      const parts = text.match(/^(?:(\d+)\s+)?(\d+)\s*\/\s*(\d+)$/);
      return parts ? Number(parts[1] || 0) + Number(parts[2]) / Number(parts[3]) : decimal(text);
   }

   function rowKey(row) {
      return [row.name, ingredientAmount(String(row.amount).trim()), String(row.unit)];
   }

   const savedKey = JSON.stringify(estimateData.savedRows.map(rowKey));
   function refreshEstimates() {
      const servings = decimal(servingsInput.value);
      const draft = Array.from(rows.children, row => ({
         row,
         name: row.querySelector('[data-ingredient-name]').value.trim(),
         amount: row.querySelector('[data-ingredient-amount]').value.trim(),
         unit: row.querySelector('[data-ingredient-unit]').value,
      })).filter(line => line.name || line.amount);
      if (useSaved) {
         useSaved.disabled = JSON.stringify(draft.map(rowKey)) !== savedKey || servings !== decimal(estimateData.savedServings);
         savedStatus.hidden = !useSaved.disabled;
      }

      let weight = 0;
      let linked = false;
      let missingWeight = false;
      let missingServingSize = false;
      const totals = Object.fromEntries(nutrients.map(key => [key, 0]));
      for (const line of draft) {
         const existing = ingredientsByName.get(line.name.toLowerCase());
         if (existing && Number(existing.recipe) > 0) {
            linked = true;
            continue;
         }
         const data = existing || Object.fromEntries(Array.from(line.row.querySelectorAll('[data-ingredient-nutrient]'),
            field => [field.dataset.ingredientNutrient, field.value]));
         const unit = units.get(line.unit);
         const amount = ingredientAmount(line.amount);
         const inCup = decimal(unit?.in_cup);
         const multiplier = decimal(unit?.multiplier);
         const ounces = inCup > 0 ? amount / inCup * decimal(data.ounces_cup)
            : multiplier === 0 ? amount * decimal(data.size) / (existing ? decimal(data.units) : 1)
            : amount * multiplier;
         if (!line.name || !Number.isFinite(amount) || amount <= 0 || !Number.isFinite(ounces) || ounces <= 0) {
            missingWeight = true;
            continue;
         }
         const grams = ounces * gramsPerOunce;
         weight += grams;
         const servingSize = decimal(data.serving_size);
         if (!(servingSize > 0)) {
            missingServingSize = true;
            continue;
         }
         for (const key of nutrients) {
            const value = decimal(data[key]);
            totals[key] += value >= 0 ? value * grams / servingSize : NaN;
         }
      }
      const ready = draft.length > 0 && servings > 0 && !linked && !missingWeight && !missingServingSize;
      const estimates = {
         ...Object.fromEntries(nutrients.map(key => [key, totals[key] / servings])),
         energy_density: totals.calories / weight,
      };
      for (const output of estimatedValues) {
         const key = output.dataset.draftNutrient;
         output.textContent = ready && Number.isFinite(estimates[key])
            ? String(Number(estimates[key].toFixed(key === 'energy_density' ? 2 : 1))) : '—';
      }
      useDraft.disabled = !ready || estimatedValues.some(output => output.textContent === '—');
      const status = !draft.length ? 'Add ingredients to see estimates.'
         : !(servings > 0) ? 'Enter a serving count to see estimates.'
         : linked ? 'For linked recipes, use the saved calculation below.'
         : missingWeight ? 'Missing ingredient amount, unit or weight conversion.'
         : missingServingSize ? 'Missing an ingredient’s serving size.'
         : useDraft.disabled ? 'Missing nutrient values. Use 0 only when the label says zero.'
         : 'Based on the current ingredients and servings.';
      if (status !== draftStatus.textContent) draftStatus.textContent = status;
   }

   function copyEstimates(outputs, key) {
      const values = new Map(Array.from(outputs, output => [output.dataset[key], output.textContent]));
      document.querySelectorAll('[data-recipe-nutrient]').forEach(input => {
         if (values.has(input.dataset.recipeNutrient)) input.value = values.get(input.dataset.recipeNutrient);
      });
      document.getElementById('use-calculated-status').textContent = 'Recipe values replaced. Review them and save when ready.';
   }

   useDraft.addEventListener('click', () => copyEstimates(estimatedValues, 'draftNutrient'));
   servingsInput.addEventListener('input', refreshEstimates);
   if (useSaved) {
      useSaved.hidden = false;
      useSaved.addEventListener('click', function () {
         copyEstimates(document.querySelectorAll('[data-calculated-nutrient]'), 'calculatedNutrient');
         document.getElementById('nutrition').scrollIntoView();
         document.querySelector('[data-recipe-nutrient]').focus({preventScroll: true});
      });
   }
   refreshEstimates();
   document.getElementById('draft-estimates').hidden = false;

   const ingredientsSection = document.querySelector('[data-scroll-to-ingredients]');
   if (ingredientsSection) ingredientsSection.scrollIntoView();

   // Keep the original HTML textarea as the fallback and submission source.
   if (typeof document.execCommand !== 'function') return;
   const source = document.getElementById('instructions');
   const editor = document.getElementById('instructions-editor');
   const toolbar = document.getElementById('instructions-toolbar');
   const original = editor.innerHTML;
   source.hidden = document.getElementById('instructions-label').hidden = true;
   editor.hidden = toolbar.hidden = false;
   toolbar.querySelectorAll('button').forEach(function (button) {
      button.addEventListener('mousedown', function (event) { event.preventDefault(); });
      button.addEventListener('click', function () {
         editor.focus();
         document.execCommand(button.dataset.command, false, null);
      });
   });
   editor.addEventListener('paste', function (event) {
      event.preventDefault();
      if (event.clipboardData) document.execCommand('insertText', false, event.clipboardData.getData('text/plain'));
   });
   editor.addEventListener('drop', function (event) { event.preventDefault(); });
   source.form.addEventListener('submit', function () {
      if (editor.innerHTML !== original) source.value = editor.innerHTML;
   });
}());
