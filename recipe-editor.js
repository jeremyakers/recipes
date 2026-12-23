(function () {
   const rows = document.getElementById('ingredient-rows');
   const template = document.getElementById('ingredient-row-template');
   const add = document.getElementById('add-ingredient');
   const empty = document.getElementById('ingredient-empty');
   const estimateData = JSON.parse(document.getElementById('recipe-estimate-data').textContent);
   const ingredientsByName = new Map();
   const importedNames = new Map();
   estimateData.ingredients.forEach(ingredient => {
      const key = ingredient.name.toLowerCase();
      if (!ingredientsByName.has(key)) ingredientsByName.set(key, ingredient);
      const alias = window.recipeIngredientKey(ingredient.name);
      importedNames.set(alias, importedNames.has(alias) ? null : ingredient.name);
   });
   const units = new Map(estimateData.units.map(unit => [String(unit.id), unit]));
   const hiddenMeasures = new WeakMap();
   const rowNames = new WeakMap();
   const nutrients = ['calories', 'carbs', 'fat', 'protein', 'fiber'];
   let nextIndex = rows.children.length;
   let refreshMatches;
   const matching = new Set();
   let problems = [];

   function blankLibraryNutrition(ingredient) {
      return ingredient && decimal(ingredient.recipe) === 0 && decimal(ingredient.serving_size) <= 0
         && nutrients.every(key => decimal(ingredient[key]) === 0);
   }

   function clearNutrition(row) {
      for (const input of row.querySelectorAll('[data-ingredient-nutrient]')) input.value = '';
      const estimate = row.querySelector('[data-cup-estimate]');
      if (estimate) estimate.value = '';
   }

   function updateIngredient(row) {
      const name = row.querySelector('[data-ingredient-name]').value.trim();
      const key = name.toLowerCase();
      const existing = ingredientsByName.get(key);
      const isNew = name !== '' && !existing;
      const editLink = row.querySelector('[data-edit-ingredient]');
      const viewLink = row.querySelector('[data-view-recipe]');
      const linked = existing && Number(existing.recipe) > 0;
      editLink.hidden = !existing;
      viewLink.hidden = !linked;
      if (existing) {
         editLink.href = `editingredient.php?ingredientid=${existing.id}&estimate=1`;
         editLink.setAttribute('aria-label', `Edit ${name} in the ingredient library (new tab)`);
         editLink.onclick = () => opened.add(existing.id);
      } else {
         editLink.removeAttribute('href');
         editLink.removeAttribute('aria-label');
         editLink.onclick = null;
      }
      if (linked) {
         viewLink.href = `showrecipe.php?recipeid=${existing.recipe}`;
         viewLink.setAttribute('aria-label', `View recipe for ${name} (new tab)`);
      } else {
         viewLink.removeAttribute('href');
         viewLink.removeAttribute('aria-label');
      }
      const blank = blankLibraryNutrition(existing);
      const complete = row.querySelector('[data-complete-existing]');
      const note = row.querySelector('[data-new-ingredient]');
      const fields = row.querySelector('[data-new-nutrition]');
      if ((rowNames.has(row) && rowNames.get(row) !== key) ||
          (complete.checked && (!blank || complete.value !== String(existing.id)))) {
         complete.checked = false;
         clearNutrition(row);
      }
      if (rowNames.has(row) && rowNames.get(row) !== key)
         row.querySelectorAll('[data-library-weight]').forEach(field => { field.value = ''; });
      rowNames.set(row, key);
      row.querySelector('[data-complete-existing-option]').hidden = complete.disabled = !blank;
      complete.value = blank ? existing.id : '';
      const message = !name ? '' : isNew
         ? 'New ingredient — saving this recipe will add it to your ingredient library.'
         : 'Existing ingredient — already in your ingredient library.';
      if (note.textContent !== message) note.textContent = message;
      fields.hidden = fields.disabled = !(isNew || complete.checked);
      const estimate = row.querySelector('[data-cup-estimate]');
      if (estimate && existing && !complete.checked) estimate.value = existing.cup_estimate || '';
      for (const key of ['size', 'ounces_cup']) {
         const conversion = fields.querySelector(`[data-ingredient-nutrient="${key}"]`);
         conversion.disabled = Boolean(complete.checked && decimal(existing[key]) > 0);
         if (conversion.disabled) conversion.value = existing[key];
      }
      const weightLabel = fields.querySelector('[data-item-weight-label]');
      const weightText = complete.checked && decimal(existing.units) > 1 ? 'Package weight (oz)' : 'Weight per item (oz)';
      if (weightLabel.textContent !== weightText) weightLabel.textContent = weightText;
   }

   function prepareRow(row) {
      row.querySelector('[data-remove-ingredient]').hidden = false;
      updateIngredient(row);
      updateMeasure(row);
   }

   // Library values plus any estimated weight this draft will add on saving.
   function withWeight(row, existing) {
      const weight = field => decimal(row.querySelector(`[data-library-weight="${field}"]`).value);
      const result = {...existing};
      if (!(decimal(result.units) > 0)) result.units = 1;
      if (!(decimal(result.size) > 0) && weight('size') > 0) result.size = weight('size') * result.units;
      if (!(decimal(result.ounces_cup) > 0) && weight('ounces_cup') > 0) result.ounces_cup = weight('ounces_cup');
      return result;
   }

   function cupEstimateNote(row, existing, complete) {
      const source = row.querySelector('[data-cup-estimate]')?.value.trim() ?? '';
      if (!source) return '';
      const entered = row.querySelector('[data-ingredient-nutrient="ounces_cup"]').value;
      const ounces = existing && (!complete || decimal(existing.ounces_cup) > 0) ? existing.ounces_cup : entered;
      return decimal(ounces) > 0
         ? `Estimated ${Number((decimal(ounces) * 28.349523125).toFixed(2))} g/cup from ${source}` : '';
   }

   function updateSummary(row, {name, existing, complete, missing} = {}) {
      const details = row.querySelector('summary');
      const summary = row.querySelector('[data-ingredient-summary]');
      const extras = [];
      if (name) {
         extras.push(existing ? 'Existing' : 'New');
         if (existing?.recipe > 0 && units.get(row.querySelector('[data-ingredient-unit]').value)?.sname === 'count')
            extras.push('1 count = 1 full batch');
         if (complete) extras.push('library update pending');
         if (matching.has(row)) extras.push('looking up nutrition');
         else if (missing?.length) extras.push(`missing ${missing.join(', ')}`);
         else if (!existing || complete) extras.push('nutrition entered');
         const estimate = cupEstimateNote(row, existing, complete);
         if (estimate) extras.push(estimate);
      }
      if (row.querySelector('[data-ingredient-unmeasured]').checked) extras.push('amount unknown');
      if (row.querySelector('[data-ingredient-comment]').value.trim()) extras.push('note added');
      const text = extras.length ? '— ' + extras.join(' · ') : '';
      if (summary.textContent !== text) summary.textContent = text;
      details.setAttribute('aria-label', (name ? `Details for ${name}` : 'Ingredient details') +
         (extras.length ? `, ${extras.join(', ')}` : ''));
   }

   function updateMeasure(row) {
      const unknown = row.querySelector('[data-ingredient-unmeasured]').checked;
      const fields = row.querySelectorAll('[data-ingredient-amount], [data-ingredient-unit]');
      if (unknown && !hiddenMeasures.has(row)) {
         hiddenMeasures.set(row, Array.from(fields, field => field.value));
         fields.forEach(field => { field.value = ''; });
      } else if (!unknown && hiddenMeasures.has(row)) {
         fields.forEach((field, index) => { field.value = hiddenMeasures.get(row)[index]; });
         hiddenMeasures.delete(row);
      }
      fields.forEach(field => { field.disabled = unknown; });
   }

   function appendRow() {
      const row = template.content.firstElementChild.cloneNode(true);
      const index = String(nextIndex++);
      row.querySelectorAll('[name]').forEach(input => { input.name = input.name.replace('__index__', index); });
      const name = row.querySelector('[data-ingredient-name]');
      name.id = `ingredient-name-${index}`;
      row.querySelector('[data-ingredient-name-label]').htmlFor = name.id;
      const complete = row.querySelector('[data-complete-existing]');
      const help = row.querySelector('[data-complete-existing-option] p');
      help.id = `complete-existing-help-${index}`;
      complete.setAttribute('aria-describedby', help.id);
      rows.append(row);
      prepareRow(row);
      empty.hidden = true;
      return row;
   }

   Array.from(rows.children).forEach(prepareRow);
   add.hidden = false;
   add.addEventListener('click', function () {
      appendRow().querySelector('[data-ingredient-name]').focus();
      refreshEstimates();
   });
   rows.addEventListener('change', function (event) {
      const row = event.target.closest('[data-ingredient-row]');
      if (event.target.matches('[data-ingredient-unmeasured]')) updateMeasure(row);
      else if (event.target.matches('[data-complete-existing]')) {
         if (!event.target.checked) clearNutrition(row);
      } else if (!event.target.matches('[data-ingredient-name], [data-ingredient-unit]')) return;
      refreshEstimates();
   });
   rows.addEventListener('input', function (event) {
      const row = event.target.closest('[data-ingredient-row]');
      if (event.target.matches('[data-ingredient-nutrient="ounces_cup"]')) {
         const estimate = row.querySelector('[data-cup-estimate]');
         if (estimate) estimate.value = '';
      }
      if (event.target.matches('[data-ingredient-name], [data-ingredient-amount], [data-ingredient-unit], [data-ingredient-comment], [data-ingredient-nutrient], [data-cup-estimate]'))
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
   const servingsInput = document.querySelector('[name=servings]');
   const estimatedValues = Array.from(document.querySelectorAll('[data-draft-nutrient]'));
   const draftStatus = document.getElementById('draft-estimate-status');
   const issues = document.getElementById('estimate-issues');
   const opened = new Set();
   window.addEventListener('focus', async () => {
      if (!opened.size) return;
      try {
         const response = await fetch('ingredient-estimates.php', {cache: 'no-store'});
         if (!response.ok) throw new Error();
         const records = await response.json();
         for (const record of records) {
            const existing = ingredientsByName.get(record.name.toLowerCase());
            if (existing?.id === record.id && opened.has(record.id)) Object.assign(existing, record);
         }
         refreshEstimates();
      } catch {
         draftStatus.textContent = 'Could not refresh the ingredient library. Return to this tab to retry.';
      }
   });
   const useDraft = document.getElementById('use-draft-estimates');
   const useSaved = document.getElementById('use-calculated-nutrition');
   const savedStatus = document.getElementById('saved-estimate-status');
   const form = document.getElementById('recipe-editor-form');
   const saveButton = form.querySelector('.save-recipe button[type=submit]');
   const warning = document.getElementById('ingredient-save-warning');
   const warningHeading = document.getElementById('ingredient-save-warning-heading');
   const saveIssues = document.getElementById('ingredient-save-issues');
   const matchAll = document.getElementById('match-ingredients');
   let saveAnyway = false;
   let finishSave = null;

   function editIngredient(line, selector) {
      line.row.querySelector('details').open = true;
      const field = line.row.querySelector(`${selector}:not(:disabled)`) || line.row.querySelector('[data-ingredient-name]');
      field.focus({preventScroll: true});
      field.scrollIntoView({block: 'center'});
   }

   function renderSaveWarning(incomplete) {
      warning.hidden = !incomplete.length;
      saveIssues.replaceChildren();
      for (const {line, reason, selector} of incomplete) {
         const item = document.createElement('li');
         const edit = document.createElement('button');
         edit.type = 'button';
         edit.textContent = `Edit ${line.name}`;
         edit.addEventListener('click', () => editIngredient(line, selector));
         item.append(edit, ` — missing ${reason}`);
         saveIssues.append(item);
      }
   }

   form.addEventListener('submit', event => {
      if (saveAnyway) return;
      const incomplete = refreshEstimates();
      if (!incomplete.length) return;
      event.preventDefault();
      if (warning.hidden) renderSaveWarning(incomplete);
      warningHeading.focus();
      warning.scrollIntoView({block: 'start'});
   });
   document.getElementById('ingredient-save-anyway').addEventListener('click', () => {
      if (warning.hidden || saveButton.disabled) return;
      saveAnyway = true;
      try {
         form.requestSubmit(saveButton);
      } finally {
         saveAnyway = false;
      }
   });
   document.getElementById('ingredient-save-match')?.addEventListener('click', () => {
      matchAll.scrollIntoView({block: 'start'});
      matchAll.focus({preventScroll: true});
      matchAll.click();
   });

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
   const savedLines = new Map(estimateData.savedRows.map(line => [line.name.toLowerCase(), line]));

   function changedLine(line) {
      const saved = savedLines.get(line.name.toLowerCase());
      return !saved || JSON.stringify(rowKey(line)) !== JSON.stringify(rowKey(saved)) ||
         line.unmeasured !== (saved.unmeasured === '1') || line.comment !== (saved.comment ?? '');
   }

   function refreshEstimates() {
      const servings = decimal(servingsInput.value);
      const draft = Array.from(rows.children, row => {
         updateIngredient(row);
         const line = {
            row,
            name: row.querySelector('[data-ingredient-name]').value.trim(),
            amount: row.querySelector('[data-ingredient-amount]').value.trim(),
            unit: row.querySelector('[data-ingredient-unit]').value,
            comment: row.querySelector('[data-ingredient-comment]').value,
            unmeasured: row.querySelector('[data-ingredient-unmeasured]').checked,
            complete: row.querySelector('[data-complete-existing]').checked,
         };
         if (!line.name) updateSummary(row);
         return line;
      }).filter(line => line.name || line.amount);
      if (useSaved) {
         useSaved.disabled = draft.some(line => line.complete) || JSON.stringify(draft.map(rowKey)) !== savedKey ||
            servings !== decimal(estimateData.savedServings);
         savedStatus.hidden = !useSaved.disabled;
      }

      let weight = 0;
      const linked = [];
      problems = [];
      const incomplete = [];
      const totals = Object.fromEntries(nutrients.map(key => [key, 0]));
      let pending = 0;
      for (const line of draft) {
         const existing = ingredientsByName.get(line.name.toLowerCase());
         const blank = blankLibraryNutrition(existing);
         const inline = !existing || line.complete;
         const unit = units.get(line.unit);
         const amount = ingredientAmount(line.amount);
         const measured = !line.unmeasured && unit && Number.isFinite(amount) && amount > 0;
         const data = inline ? Object.fromEntries(Array.from(line.row.querySelectorAll('[data-ingredient-nutrient]'),
            field => [field.dataset.ingredientNutrient, field.value])) : withWeight(line.row, existing);
         const inCup = decimal(unit?.in_cup);
         const multiplier = decimal(unit?.multiplier);
         const cupWeight = decimal(line.complete && decimal(existing.ounces_cup) > 0 ? existing.ounces_cup : data.ounces_cup);
         const itemWeight = decimal(line.complete && decimal(existing.size) > 0 ? existing.size : data.size) /
            (existing ? decimal(line.complete ? existing.units : data.units) : 1);
         const weightPerUnit = inCup > 0 ? cupWeight / inCup : multiplier === 0 ? itemWeight : multiplier;
         const servingSize = decimal(data.serving_size);
         const missing = [];
         const conversion = measured && (!Number.isFinite(weightPerUnit) || weightPerUnit <= 0)
            ? inCup > 0 ? 'weight per cup' : multiplier === 0 ? 'weight per item' : 'weight conversion' : '';
         const missingNutrients = inline ? nutrients.filter(key => !(decimal(data[key]) >= 0)) : [];
         if (blank && !line.complete) missing.push('nutrition (blank library entry)');
         else {
            if (!(servingSize > 0)) missing.push('serving size (g)');
            if (missingNutrients.length) missing.push(...missingNutrients);
         }
         if (conversion) missing.push(conversion);
         const selector = !line.name ? '[data-ingredient-name]'
            : blank && !line.complete ? '[data-complete-existing]'
            : !(servingSize > 0) ? '[data-ingredient-nutrient="serving_size"]'
            : missingNutrients.length ? `[data-ingredient-nutrient="${missingNutrients[0]}"]`
            : conversion === 'weight per cup' ? '[data-ingredient-nutrient="ounces_cup"]'
            : conversion === 'weight per item' ? '[data-ingredient-nutrient="size"]' : '[data-ingredient-unit]';
         if (line.name) {
            const waiting = matching.has(line.row);
            updateSummary(line.row, {name: line.name, existing, complete: line.complete,
               missing: waiting ? [] : inline || blank ? missing : []});
            if ((inline || blank) && missing.length && (!existing || line.complete || changedLine(line)))
               incomplete.push({line, reason: missing.join(', '), selector});
            // Keep the incomplete-save warning even while the lookup is running.
            if (waiting) {
               pending++;
               continue;
            }
         }
         if (!line.name || !measured) {
            problems.push({line, reason: !line.name ? 'ingredient name' : !unit && !line.unmeasured ? 'unit' : 'amount',
               selector: !line.name ? '[data-ingredient-name]' : !unit && !line.unmeasured ? '[data-ingredient-unit]'
                  : line.unmeasured ? '[data-ingredient-unmeasured]' : '[data-ingredient-amount]'});
            continue;
         }
         if (existing && Number(existing.recipe) > 0) {
            const profile = existing.linked;
            const portions = unit.sname === 'count' ? amount * profile?.servings
               : profile?.cups_per_serving > 0 && inCup > 0
               ? amount / inCup / profile.cups_per_serving
               : amount * weightPerUnit * gramsPerOunce / decimal(profile?.serving_size);
            if (!profile || !Number.isFinite(portions) || portions <= 0) {
               problems.push({line, existing, reason: profile ? conversion || 'linked recipe yield' : 'servings, calories or energy density in the linked recipe'});
               continue;
            }
            linked.push(`${line.name}: ${Number(portions.toFixed(3))} servings`);
            weight += profile.serving_size * portions;
            for (const key of nutrients) totals[key] += profile[key] * portions;
            continue;
         }
         if (missing.length) {
            problems.push({line, existing: !blank && existing, reason: missing.join(', '), selector});
            continue;
         }
         const grams = amount * weightPerUnit * gramsPerOunce;
         weight += grams;
         for (const key of nutrients) {
            const value = decimal(data[key]);
            totals[key] += value >= 0 ? value * grams / servingSize : NaN;
         }
      }
      const ready = draft.length > 0 && servings > 0 && !problems.length && !pending;
      issues.replaceChildren();
      issues.hidden = !problems.length;
      for (const {line, existing, reason, selector} of problems) {
         const item = document.createElement('li');
         const action = document.createElement(existing ? 'a' : 'button');
         const title = document.createElement('strong');
         title.textContent = line.name || 'Unnamed ingredient';
         action.className = 'button';
         if (existing) {
            const needsRecipe = existing.recipe > 0 && !existing.linked;
            action.textContent = needsRecipe ? 'Edit recipe ↗' : 'Edit library entry ↗';
            action.setAttribute('aria-label', needsRecipe ? `Edit nutrition for ${line.name} in the linked recipe (new tab)`
               : `Edit ${line.name} in the ingredient library (new tab)`);
            action.href = needsRecipe ? `editrecipe.php?recipeid=${existing.recipe}#nutrition`
               : `editingredient.php?ingredientid=${existing.id}&estimate=1`;
            action.target = '_blank';
            action.rel = 'noopener';
            action.addEventListener('click', () => opened.add(existing.id));
         } else {
            action.type = 'button';
            action.textContent = reason === 'amount' ? 'Edit amount' : 'Edit ingredient';
            action.setAttribute('aria-label', `${action.textContent}: ${title.textContent}`);
            action.addEventListener('click', () => editIngredient(line, selector));
         }
         const description = document.createElement('span');
         description.textContent = line.unmeasured ? 'Amount marked unknown. Uncheck “Amount unknown” to enter one.' : `Missing ${reason}.`;
         item.append(title, description, action);
         issues.append(item);
      }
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
         : pending ? 'Looking up nutrition for imported ingredients…'
         : !(servings > 0) ? 'Enter a serving count to see estimates.'
         : problems.length ? 'Estimates need the details below. Library entries open in a new tab.'
         : useDraft.disabled ? 'Missing nutrient values. Use 0 only when the label says zero.'
         : linked.length ? `Includes linked recipes (${linked.join('; ')}). Their weights are estimated from calories and energy density.`
         : 'Based on the current ingredients and servings.';
      if (status !== draftStatus.textContent) draftStatus.textContent = status;
      if (!warning.hidden) renderSaveWarning(incomplete);
      refreshMatches?.();
      return incomplete;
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
   const source = document.getElementById('instructions');
   const editor = document.getElementById('instructions-editor');
   const toolbar = document.getElementById('instructions-toolbar');
   if (typeof document.execCommand === 'function') {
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
   }

   if (document.getElementById('match-ingredients')) {
      refreshMatches = window.setupRecipeMatches({
         rows, form: source.form, ingredientsByName, units, nutrients, decimal, ingredientAmount,
         instructions: () => editor.hidden ? source.value : editor.innerText,
         pending: matching, onSettled: () => { refreshEstimates(); finishSave?.(); },
      });
   }

   window.setupRecipeScale(rows, ingredientAmount);
   const importPanel = document.getElementById('import');
   if (importPanel) setupImport();

   function setupImport() {
      const controls = document.getElementById('recipe-import-controls');
      const text = document.getElementById('recipe-import-text');
      const file = document.getElementById('recipe-import-image');
      const choosePhotos = document.getElementById('recipe-import-choose');
      const photoCount = document.getElementById('recipe-import-photo-count');
      const attachments = document.getElementById('recipe-import-attachments');
      const useInstructions = document.getElementById('recipe-import-current');
      const mode = document.getElementById('recipe-import-mode');
      const replaceOption = document.getElementById('recipe-import-replace-option');
      const replace = document.getElementById('recipe-import-replace');
      const start = document.getElementById('recipe-import-start');
      const status = document.getElementById('recipe-import-status');
      const duplicatePanel = document.getElementById('recipe-duplicates');
      const duplicateMatches = document.getElementById('recipe-duplicate-matches');
      const duplicateRename = document.getElementById('recipe-duplicate-rename');
      const duplicateName = document.getElementById('recipe-duplicate-name');
      const form = source.form;
      const category = form.elements.category;
      const clean = value => typeof value === 'string' ? value.trim() : '';
      const nameKey = name => name.trim().replace(/\s+/g, ' ').toLowerCase();
      let categorySet = importPanel.dataset.hasRecipe === '1' || category.hasAttribute('data-category-set');
      const images = new Map();
      let pendingImport = null;
      let cancelHandoff = null;
      const uploadLimit = Number(importPanel.dataset.uploadLimit);
      const totalLimit = Number(document.getElementById('recipe-photos').dataset.photoTotal);
      let nextImage = 1;
      const unitIds = new Map(estimateData.units.map(unit => [unit.sname.trim().toLowerCase(), String(unit.id)]));
      const freshRows = new Set();
      function matchImportedRows() {
         if (refreshMatches?.needsWeight)
            Array.from(rows.children).filter(refreshMatches.needsWeight).forEach(row => freshRows.add(row));
         const fresh = Array.from(freshRows).filter(row => row.parentElement === rows);
         freshRows.clear();
         if (!fresh.length || !refreshMatches?.autoMatch) return;
         refreshMatches.autoMatch(fresh);
         refreshEstimates();
      }
      const review = importPanel.dataset.hasRecipe === '1' ? window.setupRecipeReview({
         savedRows: estimateData.savedRows,
         form, rows, editor, source, start, status, clean, nameKey, decimal, ingredientAmount, importedMeasure,
         addIngredient: (name, measure) => fillImportedRow(blankIngredientRow() || appendRow(), name, measure),
         replaceIngredient(row, name, measure) {
            const replacement = appendRow();
            fillImportedRow(replacement, name, measure);
            row.replaceWith(replacement);
         },
         prepareRow, resolveIngredientName,
         setCategory: value => { category.value = value; categorySet = true; },
         afterApply(save) {
            refreshEstimates();
            refreshInstructionsButton();
            finishSave = save ? saveReviewed : null;
            matchImportedRows();
            if (!matching.size) finishSave?.();
         },
      }) : null;

      // Saves once every ingredient is worked out. A recipe on a page not imported
      // yet links itself when that page arrives, so it does not hold up the save.
      function saveReviewed() {
         finishSave = null;
         const recipes = new Set(refreshMatches?.recipeRows?.() || []);
         const open = new Set([...refreshEstimates(), ...problems.filter(({line}) => !line.unmeasured)]
            .map(item => item.line).filter(line => !recipes.has(line.row)));
         document.getElementById('pdf-review-mark').checked = true;
         if (open.size) {
            status.textContent = `Almost done. Check ${Array.from(open, line => line.name || 'the unnamed ingredient').join(', ')}, then tap Save recipe.`;
            document.getElementById('draft-estimates').scrollIntoView({block: 'start'});
            return;
         }
         saveAnyway = true;
         try {
            form.requestSubmit(saveButton);
         } finally {
            saveAnyway = false;
         }
      }

      function showMarginNotes(lines) {
         const panel = document.getElementById('margin-notes');
         const list = panel.querySelector('ul');
         list.replaceChildren();
         for (const line of lines) {
            if (!clean(line.handwritten)) continue;
            const item = document.createElement('li');
            item.textContent = `${line.name}: printed ${line.amount || 'unknown'} ${line.unit} · pencil ${line.handwritten}`;
            list.append(item);
         }
         panel.hidden = !list.children.length;
      }
      text.addEventListener('input', () => showMarginNotes([]));

      document.querySelector('#margin-notes a').addEventListener('click', () => {
         document.getElementById('batch-scale').open = true;
      });

      function invalidateDuplicates(notify = true) {
         if (!pendingImport) return false;
         cancelHandoff?.();
         pendingImport = null;
         if (duplicatePanel.contains(document.activeElement)) start.focus();
         duplicatePanel.hidden = true;
         duplicateMatches.replaceChildren();
         if (notify) status.textContent = 'Import inputs changed. Import again to check for saved recipes.';
         return true;
      }

      function duplicateTitleKey(name) {
         return clean(name).replace(/['’]/g, '').replace(/&/g, ' and ')
            .toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
      }

      function showDuplicates(recipe, matches, input, replaceMarkup) {
         const exactNames = matches.filter(match => match.exact).map(match => duplicateTitleKey(match.name));
         pendingImport = {recipe, input, images: Array.from(images.values(), image => image.file), replaceMarkup, exactNames};
         duplicateRename.hidden = !exactNames.length;
         const currentName = form.elements.name.value;
         duplicateName.value = exactNames.includes(duplicateTitleKey(currentName)) ? '' : currentName;
         duplicateName.setCustomValidity('');
         for (const match of matches) {
            const item = document.createElement('li');
            const name = document.createElement('strong');
            const details = document.createElement('span');
            const button = document.createElement('button');
            name.textContent = match.name;
            details.textContent = ' — ' + [
               match.category, `${match.servings} serving${match.servings === 1 ? '' : 's'}`,
               match.exact ? 'Same title' : '',
            ].filter(Boolean).join(' · ');
            button.type = 'button';
            button.className = 'button recipe-duplicate-review';
            button.textContent = 'Review existing';
            button.setAttribute('aria-label', `Review existing: ${match.name} (new tab)`);
            button.addEventListener('click', () => openDuplicateReview(match.id));
            item.append(name, details, button);
            duplicateMatches.append(item);
         }
         duplicatePanel.hidden = false;
         document.getElementById('recipe-duplicates-heading').focus();
         status.textContent = 'No recipe details have been added. Choose how to continue.';
      }

      duplicateName?.addEventListener('input', () => duplicateName.setCustomValidity(''));
      document.getElementById('recipe-duplicate-continue')?.addEventListener('click', () => {
         if (!pendingImport) return;
         const {recipe, replaceMarkup, exactNames} = pendingImport;
         if (exactNames.length) {
            const key = duplicateTitleKey(duplicateName.value);
            if (!key || exactNames.includes(key)) {
               duplicateName.setCustomValidity('Enter a different name for the new recipe.');
               duplicateName.reportValidity();
               return;
            }
            form.elements.name.value = duplicateName.value.trim();
         }
         invalidateDuplicates(false);
         images.forEach(image => image.attach());
         applyRecipe(recipe, true, replaceMarkup);
      });

      // The destination asks for the import once its editor is ready. The files
      // travel only between these two same-origin windows, never in the URL.
      const origin = window.location.origin;
      const handoffTimeout = 15000;
      function openDuplicateReview(id) {
         if (!pendingImport) return;
         const url = new URL('editrecipe.php', window.location.href);
         url.search = new URLSearchParams({recipeid: id, review: '1', import_review: '1'});
         url.hash = 'import';
         const target = window.open(url, '_blank');
         if (!target) {
            status.textContent = 'The review tab was blocked. Allow pop-ups and choose Review existing again.';
            return;
         }
         cancelHandoff?.();
         const {recipe, input, images} = pendingImport;
         function send(event) {
            if (event.origin !== origin || event.source !== target ||
                event.data?.type !== 'recipe-import-ready' || event.data.id !== String(id)) return;
            cancelHandoff();
            target.postMessage({type: 'recipe-import-result', id: String(id), recipe, input, images}, origin);
            status.textContent = 'Review opened in a new tab. Your current draft is unchanged.';
         }
         const timer = window.setTimeout(() => {
            cancelHandoff();
            status.textContent = 'The review tab did not receive the import. Choose Review existing again to retry.';
         }, handoffTimeout);
         cancelHandoff = () => {
            window.clearTimeout(timer);
            window.removeEventListener('message', send);
            cancelHandoff = null;
         };
         window.addEventListener('message', send);
         status.textContent = 'Opening the review tab…';
      }

      if (review && mode.value === 'review' && window.opener &&
          new URLSearchParams(window.location.search).get('import_review') === '1') {
         document.addEventListener('DOMContentLoaded', () => {
            const opener = window.opener;
            const id = form.elements.recipeid.value;
            const draft = review.snapshot();
            async function receive(event) {
               if (event.origin !== origin || event.source !== opener ||
                   event.data?.type !== 'recipe-import-result' || event.data.id !== id) return;
               const data = event.data;
               if (!Array.isArray(data.recipe?.lines) || typeof data.input !== 'string' ||
                   !Array.isArray(data.images) || !data.images.every(image => image instanceof File)) return;
               stop();
               history.replaceState(null, '', `editrecipe.php?recipeid=${id}&review=1#import`);
               text.value = data.input;
               for (const file of data.images) await addImage(file);
               setBusy(false);
               showMarginNotes(data.recipe.lines);
               review.show(data.recipe, Array.from(images.values()), data.input, draft);
            }
            function stop() {
               window.clearTimeout(timer);
               window.removeEventListener('message', receive);
            }
            const timer = window.setTimeout(() => {
               stop();
               setBusy(false);
               status.textContent = 'No import was received. Retry from the original tab.';
            }, handoffTimeout);
            window.addEventListener('message', receive);
            setBusy(true);
            status.textContent = 'Waiting for the import from the original tab…';
            opener.postMessage({type: 'recipe-import-ready', id}, origin);
         }, {once: true});
      }

      function instructionsText() {
         return (editor.hidden ? source.value : editor.innerText).trim();
      }

      function instructionsMarkup() {
         return editor.hidden ? source.value : editor.innerHTML;
      }

      function refreshInstructionsButton() {
         useInstructions.hidden = !instructionsText();
         replaceOption.hidden = mode.value !== 'whole' || useInstructions.hidden;
         if (replaceOption.hidden) replace.checked = false;
      }

      function refreshMode() {
         const reviewing = mode.value === 'review';
         start.textContent = reviewing ? 'Review suggestions' : 'Import to draft';
         document.getElementById('recipe-import-photo-help').hidden = reviewing;
         document.getElementById('recipe-review-photo-help').hidden = !reviewing;
         refreshInstructionsButton();
      }

      category.addEventListener('change', () => { categorySet = true; });
      mode.addEventListener('change', () => { review?.invalidate(); invalidateDuplicates(); refreshMode(); });
      text.addEventListener('input', () => { review?.invalidate(); invalidateDuplicates(); });
      replace.addEventListener('change', () => invalidateDuplicates());
      [source, editor].forEach(field => field.addEventListener('input', refreshInstructionsButton));
      useInstructions.addEventListener('click', function () {
         const current = instructionsText();
         if (!current) return;
         const pasted = text.value.trim();
         if (!pasted.includes(current)) {
            text.value = [pasted, current].filter(Boolean).join('\n\n');
            review?.invalidate();
            if (invalidateDuplicates()) {
               text.focus();
               return;
            }
         }
         status.textContent = 'Current instructions are included in the import text.';
         text.focus();
      });
      refreshMode();
      controls.hidden = false;

      function refreshPhotoCount() {
         attachments.hidden = images.size === 0;
         choosePhotos.textContent = images.size ? 'Add more photos' : 'Choose photos';
         photoCount.textContent = `${images.size} photo${images.size === 1 ? '' : 's'} added`;
      }

      async function savedDigest(blob) {
         if (!window.crypto?.subtle) return '';
         const bytes = await crypto.subtle.digest('SHA-256', await blob.arrayBuffer());
         return Array.from(new Uint8Array(bytes), byte => byte.toString(16).padStart(2, '0')).join('');
      }

      async function addImage(blob, original = blob) {
         const digest = await savedDigest(blob);
         if (digest && Array.from(images.values()).some(image => image.digest === digest)) return;
         // The picker re-encodes images, whereas PDF review uses the original JPEG.
         const saved = new Set(Array.from(document.querySelectorAll('#recipe-photo-list [data-photo-digest]'),
            row => row.dataset.photoDigest).filter(Boolean));
         const attached = saved.has(digest) || (saved.size > 0 && original !== blob && saved.has(await savedDigest(original)));
         const number = nextImage++;
         const compressedFile = new File([blob], `recipe-${number}.jpg`, {type: blob.type});
         const item = document.createElement('li');
         const preview = document.createElement('img');
         const remove = document.createElement('button');
         const pending = document.createElement('small');
         const url = URL.createObjectURL(compressedFile);
         const image = {
            file: compressedFile, url, digest, label: `Photo ${number}`, dispatched: Boolean(attached),
            attach() {
               if (image.dispatched) return;
               image.dispatched = true;
               pending.textContent = 'Selected to attach on save';
               document.dispatchEvent(new CustomEvent('recipe-import-image', {detail: {file: compressedFile, preview}}));
            },
         };
         preview.src = url;
         preview.alt = `Photo ${number}`;
         preview.dataset.photoDigest = digest;
         if (attached) preview.dataset.attached = '1';
         pending.textContent = attached ? 'Already attached' : 'Ready to read';
         const hold = mode.value === 'review';
         remove.type = 'button';
         remove.className = 'button';
         remove.disabled = true;
         remove.textContent = 'Remove';
         remove.setAttribute('aria-label', `Remove photo ${number}`);
         remove.addEventListener('click', function () {
            const invalidated = review?.invalidate() || invalidateDuplicates();
            showMarginNotes([]);
            URL.revokeObjectURL(url);
            images.delete(remove);
            item.remove();
            refreshPhotoCount();
            if (image.dispatched && !attached)
               document.dispatchEvent(new CustomEvent('recipe-import-remove', {detail: {file: compressedFile}}));
            if (!invalidated) status.textContent = 'Photo removed.';
            choosePhotos.focus();
         });
         images.set(remove, image);
         const full = document.createElement('a');
         full.href = url;
         full.target = '_blank';
         full.rel = 'noopener';
         full.append(preview);
         item.append(full, pending, remove);
         attachments.append(item);
         refreshPhotoCount();
         if (!hold) image.attach();
      }

      async function attachImages(blobs) {
         showMarginNotes([]);
         const invalidated = review?.invalidate();
         const duplicatesInvalidated = invalidateDuplicates();
         setBusy(true);
         status.textContent = 'Preparing photos…';
         let failed = 0;
         let limitReached = false;
         let totalSize = Array.from(images.values()).reduce((total, image) => total + image.file.size, 0);
         for (const blob of blobs) {
            if (images.size >= uploadLimit || totalSize >= totalLimit) {
               limitReached = true;
               break;
            }
            try {
               const compressed = await compressImage(blob);
               if (totalSize + compressed.size > totalLimit) {
                  limitReached = true;
                  continue;
               }
               await addImage(compressed, blob);
               totalSize += compressed.size;
            } catch {
               failed++;
            }
         }
         setBusy(false);
         status.textContent = [
            failed ? `Could not read ${failed} photo${failed === 1 ? '' : 's'}. Try JPG, PNG or a screenshot.` : '',
            limitReached ? 'Upload limit reached. Remove a photo to add more.' : '',
            invalidated ? 'Run review again to see updated suggestions.' : '',
            duplicatesInvalidated ? 'Import again to check for saved recipes.' : '',
         ].filter(Boolean).join(' ');
      }

      function setBusy(busy) {
         [start, file, choosePhotos, mode, replace, useInstructions, ...images.keys()].forEach(field => { field.disabled = busy; });
         text.readOnly = busy;
         if (form.elements.lines_complete)
            form.querySelector('.save-recipe button[type=submit]').disabled = busy;
      }

      choosePhotos.addEventListener('click', () => file.click());
      file.addEventListener('change', function () {
         const blobs = Array.from(file.files);
         file.value = '';
         if (blobs.length && !start.disabled) attachImages(blobs);
      });
      text.addEventListener('paste', function (event) {
         if (!event.clipboardData || start.disabled) return;
         const blobs = Array.from(event.clipboardData.files).filter(file => file.type.startsWith('image/'));
         if (!blobs.length) return;
         const pasted = event.clipboardData.getData('text/plain');
         event.preventDefault();
         if (pasted) text.setRangeText(pasted, text.selectionStart, text.selectionEnd, 'end');
         attachImages(blobs);
      });

      start.addEventListener('click', async function () {
         const input = text.value.trim();
         if (!input && !images.size) {
            status.textContent = 'Paste recipe text or choose photos first.';
            text.focus();
            return;
         }
         const body = new FormData();
         showMarginNotes([]);
         body.append('recipe_token', form.elements.recipe_token.value);
         body.append('text', input);
         images.forEach(image => body.append('image[]', image.file));
         const reviewing = mode.value === 'review';
         review?.invalidate(false);
         invalidateDuplicates(false);
         const draft = reviewing ? review.snapshot() : null;
         const whole = mode.value === 'whole';
         const checkingDuplicates = whole && duplicatePanel;
         if (checkingDuplicates) body.append('check_duplicates', '1');
         const replaceMarkup = whole && replace.checked ? instructionsMarkup() : null;
         replace.checked = false;
         setBusy(true);
         status.textContent = 'Reading recipe…';
         try {
            const response = await fetch('importrecipe.php', {method: 'POST', body});
            const result = await response.json();
            if (typeof result?.error === 'string' && result.error) {
               status.textContent = result.error;
            } else if (response.ok && Array.isArray(result?.recipe?.lines)) {
               showMarginNotes(result.recipe.lines);
               if (reviewing) review.show(result.recipe, Array.from(images.values()), input, draft);
               else if (checkingDuplicates && Array.isArray(result.matches) && result.matches.length) {
                  showDuplicates(result.recipe, result.matches, input, replaceMarkup);
               }
               else {
                  images.forEach(image => image.attach());
                  applyRecipe(result.recipe, whole, replaceMarkup);
               }
            } else {
               throw new Error();
            }
         } catch {
            status.textContent = 'Import failed. Your draft is unchanged. Try again or enter the recipe below.';
         } finally {
            setBusy(false);
         }
      });

      // A scanned PDF proposal arrives with its extracted recipe and private
      // source pages; review.show handles them like an import for saved
      // recipes, applyRecipe fills a new draft when the scan was uncertain.
      const pdfItem = importPanel.dataset.pdfItem || '';
      if (pdfItem) loadPdfItem();

      async function loadPdfItem() {
         setBusy(true);
         status.textContent = 'Loading the scanned recipe…';
         try {
            const response = await fetch(`pdf-draft.php?item=${encodeURIComponent(pdfItem)}`,
               {headers: {Accept: 'application/json'}});
            const result = await response.json();
            if (typeof result?.error === 'string' && result.error)
               throw new Error(result.error);
            if (!response.ok || !Array.isArray(result?.recipe?.lines) || !Array.isArray(result?.pages))
               throw new Error();
            const blobs = await Promise.all(result.pages.map(page =>
               fetch(`pdf-draft.php?item=${encodeURIComponent(pdfItem)}&page=${encodeURIComponent(page)}`)
                  .then(reply => {
                     if (!reply.ok) throw new Error();
                     return reply.blob();
                  })));
            // Imports read before whole-page text was kept are read once more; the first reading still works.
            if (!result.recipe.full_text) {
               status.textContent = 'Reading the full page…';
               const reply = await fetch(`pdf-text.php?item=${encodeURIComponent(pdfItem)}`,
                  {signal: AbortSignal.timeout(90000)}).catch(() => null);
               const text = reply?.ok ? await reply.json().catch(() => null) : null;
               if (clean(text?.instructions)) Object.assign(result.recipe, {instructions: text.instructions, estimated_minutes: text.minutes});
            }
            if (Number(result.recipe.estimated_minutes) > 0) result.recipe.time = String(result.recipe.estimated_minutes);
            const draft = review?.snapshot() ?? null;
            for (const blob of blobs) await addImage(blob);
            showMarginNotes(result.recipe.lines);
            if (review && mode.value === 'review')
               review.show(result.recipe, Array.from(images.values()), '', draft);
            else {
               images.forEach(image => image.attach());
               applyRecipe(result.recipe, true, null);
            }
         } catch (error) {
            status.textContent = error.message || 'The scanned recipe could not be loaded. Enter it below instead.';
         } finally {
            setBusy(false);
         }
      }

      function blankIngredientRow() {
         return Array.from(rows.children).find(row => Array.from(row.querySelectorAll('input, select'))
            .every(field => field.type === 'checkbox' ? !field.checked : !field.value));
      }

      function importedMeasure(line) {
         const amount = clean(line.amount);
         const unit = clean(line.unit);
         // Keep unsupported source quantities and directions such as "to taste" unknown.
         if (!amount && !unit && /^(?:\(?\s*(?:page|p\.?)\s*\d+\s*\)?)?$/i.test(clean(line.comment))) {
            const name = resolveIngredientName(clean(line.name));
            if (ingredientsByName.get(name?.toLowerCase())?.recipe > 0 && unitIds.has('count')) {
               return {amount: '1', unit: 'count', unitId: unitIds.get('count'), number: 1,
                  measured: true, assumed: true, comment: [clean(line.comment), 'Assumed full batch'].filter(Boolean).join(' — ')};
            }
         }
         const unitId = unitIds.get(unit.toLowerCase());
         const number = ingredientAmount(amount);
         const measured = Number.isFinite(number) && number > 0 && unitId !== undefined;
         const comment = [
            clean(line.comment), !measured && (amount || unit) ? `Source measure: ${[amount, unit].filter(Boolean).join(' ')}` : '',
         ].filter(Boolean).join(' — ');
         return {amount, unit, unitId, number, measured, comment};
      }

      function resolveIngredientName(name) {
         return ingredientsByName.get(name.toLowerCase())?.name
            || importedNames.get(window.recipeIngredientKey(name)) || null;
      }

      function fillImportedRow(row, name, {amount, unitId, measured, comment}) {
         const ingredient = resolveIngredientName(name) || name;
         const record = ingredientsByName.get(ingredient.toLowerCase());
         if (!record || blankLibraryNutrition(record) || !measured) freshRows.add(row);
         row.querySelector('[data-ingredient-name]').value = ingredient;
         row.querySelector('[data-ingredient-amount]').value = measured ? amount : '';
         row.querySelector('[data-ingredient-unit]').value = measured ? unitId : '';
         row.querySelector('[name$="[comment]"]').value = window.slicedNote(name, ingredient, comment);
         row.querySelector('[data-ingredient-unmeasured]').checked = !measured;
         prepareRow(row);
      }

      function applyRecipe(recipe, whole, replaceMarkup) {
         let added = 0;
         let duplicates = 0;
         let unknown = 0;
         let copied = 0;
         let kept = 0;
         let instructionsReplaced = false;
         let unmatchedCategory = false;
         const names = new Set(Array.from(rows.children, row => window.recipeIngredientKey(row.querySelector('[data-ingredient-name]').value)));
         let blankRow = blankIngredientRow();
         for (const line of recipe.lines) {
            const name = clean(line?.name);
            const key = window.recipeIngredientKey(name);
            if (!key) continue;
            if (names.has(key)) {
               duplicates++;
               continue;
            }
            names.add(key);
            const row = blankRow || appendRow();
            blankRow = null;
            const measure = importedMeasure(line);
            fillImportedRow(row, name, measure);
            added++;
            if (!measure.measured) unknown++;
         }
         if (whole) {
            for (const field of ['name', 'servings', 'time', ...nutrients, 'ed']) {
               const value = clean(recipe[field]);
               if (!value) continue;
               const input = form.elements[field];
               if (input.value.trim()) {
                  if (input.value.trim() !== value) kept++;
               } else if (field === 'name' || Number.isFinite(decimal(value))) {
                  input.value = value;
                  copied++;
               }
            }
            const label = clean(recipe.category);
            if (label) {
               const option = Array.from(category.options).find(option =>
                  option.value === label || nameKey(option.text) === nameKey(label));
               if (categorySet) {
                  if (!option || category.value !== option.value) kept++;
               } else if (option) {
                  category.value = option.value;
                  categorySet = true;
                  copied++;
               } else {
                  unmatchedCategory = true;
               }
            }
            const instructions = clean(recipe.instructions);
            if (instructions) {
               const current = instructionsText();
               const populated = current || (!editor.hidden && editor.querySelector('img'));
               const canReplace = replaceMarkup !== null && replaceMarkup === instructionsMarkup();
               if (populated && !canReplace) {
                  if (current !== instructions) kept++;
               } else if (current !== instructions) {
                  const plain = document.createElement('div');
                  instructions.split(/\r\n?|\n/).forEach((line, index) => {
                     if (index) plain.append(document.createElement('br'));
                     plain.append(line);
                  });
                  if (editor.hidden) source.value = plain.innerHTML;
                  else editor.replaceChildren(...plain.childNodes);
                  if (populated) instructionsReplaced = true;
                  else copied++;
               }
            }
         }
         refreshEstimates();
         refreshInstructionsButton();
         matchImportedRows();
         status.textContent = [
            `${added} ingredient${added === 1 ? '' : 's'} added.`,
            duplicates ? `${duplicates} duplicate${duplicates === 1 ? '' : 's'} skipped.` : '',
            unknown ? `${unknown} added with an unknown amount. Check their notes.` : '',
            copied ? `${copied} recipe field${copied === 1 ? '' : 's'} filled.` : '',
            kept ? `${kept} existing field${kept === 1 ? '' : 's'} kept.` : '',
            instructionsReplaced ? 'Instructions replaced.' : '',
            unmatchedCategory ? 'Imported category did not match; choose one below.' : '',
            added || copied || instructionsReplaced ? 'Review the draft before saving.' : 'No changes to the draft.',
         ].filter(Boolean).join(' ');
      }
   }

   async function compressImage(blob) {
      const url = URL.createObjectURL(blob);
      try {
         const photo = new Image();
         photo.src = url;
         await photo.decode();
         const canvas = document.createElement('canvas');
         const context = canvas.getContext('2d');
         let scale = Math.min(1, 2000 / Math.max(photo.naturalWidth, photo.naturalHeight));
         for (let attempt = 0; attempt < 5; attempt++, scale *= 0.75) {
            canvas.width = Math.max(1, Math.round(photo.naturalWidth * scale));
            canvas.height = Math.max(1, Math.round(photo.naturalHeight * scale));
            context.fillStyle = '#fff';
            context.fillRect(0, 0, canvas.width, canvas.height);
            context.drawImage(photo, 0, 0, canvas.width, canvas.height);
            const jpeg = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.85));
            if (jpeg?.type === 'image/jpeg' && jpeg.size > 0 && jpeg.size < 2000000) return jpeg;
         }
         throw new Error();
      } finally {
         URL.revokeObjectURL(url);
      }
   }
}());
