(function () {
   const details = {name: 'Name', servings: 'Servings', time: 'Time (minutes)'};
   const nutrition = {calories: 'Calories', carbs: 'Carbs (g)', fat: 'Fat (g)', protein: 'Protein (g)',
      fiber: 'Fiber (g)', ed: 'Energy density (kcal/g)'};

   window.setupRecipeReview = function ({
      form, rows, editor, source, start, status, clean, nameKey, decimal, ingredientAmount, importedMeasure,
      addIngredient, prepareRow, setCategory, afterApply,
   }) {
      const panel = document.getElementById('recipe-review');
      const groups = document.getElementById('recipe-review-groups');
      const applySelected = document.getElementById('recipe-review-apply-selected');
      const staleMessage = 'The draft or import changed. Run review again to see updated suggestions.';
      let changes = [];
      let reviewedDraft = null;

      function snapshot() {
         return JSON.stringify([
            editor.hidden ? source.value : editor.innerHTML,
            Array.from(form.elements).filter(field => !field.closest('#batch-scale') && field.matches('input:not([type=file]), select, textarea'))
               .map(field => [field.name, field.value, field.checked]),
         ]);
      }

      function invalidate(notify = true) {
         if (panel.hidden) return false;
         if (panel.contains(document.activeElement)) start.focus();
         panel.hidden = true;
         groups.replaceChildren();
         changes = [];
         reviewedDraft = null;
         if (notify) status.textContent = staleMessage;
         return true;
      }

      function checkDraft() {
         if (reviewedDraft !== null && reviewedDraft !== snapshot()) invalidate();
      }
      for (const event of ['input', 'change', 'click']) form.addEventListener(event, checkDraft);

      function apply(all) {
         checkDraft();
         const selected = changes.filter(change => all || change.checkbox.checked);
         if (!selected.length) return;
         invalidate(false);
         // Edits to the instructions use positions in the original draft.
         selected.filter(change => change.text).reverse().forEach(change => change.apply());
         selected.filter(change => !change.text).forEach(change => change.apply());
         afterApply();
         status.textContent = `${selected.length} change${selected.length === 1 ? '' : 's'} applied to the draft. Save recipe when ready.`;
      }

      function setSelection(checked) {
         changes.forEach(change => { change.checkbox.checked = checked; });
         updateSelection();
      }

      function updateSelection() {
         applySelected.disabled = !changes.some(change => change.checkbox.checked);
      }
      document.getElementById('recipe-review-select-all').addEventListener('click', () => setSelection(true));
      document.getElementById('recipe-review-select-none').addEventListener('click', () => setSelection(false));
      document.getElementById('recipe-review-apply-all').addEventListener('click', () => apply(true));
      applySelected.addEventListener('click', () => apply(false));
      groups.addEventListener('change', updateSelection);

      function show(recipe, images, pasted, draft) {
         if (draft !== snapshot()) {
            status.textContent = staleMessage;
            return;
         }
         const recipeDetails = scalarChanges(recipe, details, pasted);
         const category = form.elements.category;
         const categoryLabel = clean(recipe.category);
         const option = categoryLabel && Array.from(category.options).find(item =>
            item.value === categoryLabel || nameKey(item.text) === nameKey(categoryLabel));
         if (option && option.value !== category.value)
            recipeDetails.splice(1, 0, {label: 'Category', before: category.selectedOptions[0]?.text,
               after: option.text, apply: () => setCategory(option.value)});

         const instructions = clean(recipe.instructions);
         const textChanges = instructions ? window.recipeTextChanges(editor, source, instructions)
            .map(change => ({...change, text: true})) : [];
         const photos = images.filter(image => !image.dispatched).map(image => ({
            label: image.label, before: 'Not attached', after: 'Attach to draft (home only)',
            image: image.url, apply: image.attach,
         }));
         renderGroup('Ingredients', ingredientChanges(recipe.lines));
         renderGroup('Recipe details', recipeDetails);
         renderGroup('Nutrition per serving', scalarChanges(recipe, nutrition, pasted));
         renderGroup('Instructions', textChanges);
         if (textChanges.length) {
            const context = document.createElement('details');
            const summary = document.createElement('summary');
            summary.textContent = 'Compare full instructions';
            const comparison = document.createElement('div');
            comparison.className = 'recipe-review-comparison';
            comparison.append(renderValue('Current', editor.hidden ? source.value : editor.innerText),
               renderValue('Source', instructions));
            context.append(summary, comparison);
            groups.lastElementChild.append(context);
         }
         renderGroup('Photos', photos);
         if (!changes.length) {
            status.textContent = 'No changes suggested. Your draft is unchanged.';
            return;
         }
         reviewedDraft = draft;
         updateSelection();
         panel.hidden = false;
         document.getElementById('recipe-review-heading').focus();
         status.textContent = 'Choose what to apply. Nothing is saved until you save the recipe.';
      }

      function scalarChanges(recipe, labels, pasted) {
         const items = [];
         for (const [key, label] of Object.entries(labels)) {
            const field = form.elements[key];
            const before = field.value.trim();
            const after = clean(recipe[key]);
            if (!after) continue;
            if (key === 'name') {
               if (nameKey(before) === nameKey(after)) continue;
            } else {
               const number = decimal(after);
               if (!Number.isFinite(number) || decimal(before) === number) continue;
               if (key === 'time' && before && isStepTime(number, recipe.instructions, pasted)) continue;
            }
            items.push({label, before, after, apply: () => { field.value = after; }});
         }
         return items;
      }

      // A time quoted inside a cooking step is not evidence for replacing the recipe's total time.
      function isStepTime(minutes, instructions, pasted) {
         const duration = /(\d+(?:\.\d+)?)(?:\s*[-–]\s*(\d+(?:\.\d+)?))?\s*(h(?:ours?|rs?)?|m(?:in(?:ute)?s?)?|s(?:ec(?:ond)?s?)?)\b/gi;
         const matches = text => Array.from(text.matchAll(duration), match => {
            const unit = match[3][0].toLowerCase();
            const scale = unit === 'h' ? 60 : unit === 's' ? 1 / 60 : 1;
            return [Number(match[1]) * scale, Number(match[2] ?? match[1]) * scale];
         }).some(([first, last]) => minutes >= first && minutes <= last);
         const total = pasted.match(/(?:^|\n)\s*total(?:\s+(?:cook(?:ing)?|recipe))?\s+time\b[^\r\n]*/i)?.[0];
         return matches(clean(instructions)) && !(total && matches(total));
      }

      function ingredientChanges(lines) {
         const existing = new Map();
         for (const row of rows.children) {
            const key = window.recipeIngredientKey(row.querySelector('[data-ingredient-name]').value);
            if (!existing.has(key)) existing.set(key, []);
            existing.get(key).push(row);
         }
         const suggestions = [];
         const seen = new Set();
         for (const line of lines) {
            const name = clean(line?.name);
            const key = window.recipeIngredientKey(name);
            if (!key || seen.has(key)) continue;
            seen.add(key);
            const measure = importedMeasure(line);
            const proposedAmount = measure.measured ? `${measure.amount} ${measure.unit}` : 'Amount unknown';
            const matches = existing.get(key);
            if (!matches) {
               suggestions.push({label: name, before: 'Not in draft',
                  after: [proposedAmount, measure.comment].filter(Boolean).join(' — '),
                  apply: () => addIngredient(name, measure)});
               continue;
            }
            if (matches.length !== 1 || !measure.measured) continue;
            const [row] = matches;
            const amount = row.querySelector('[data-ingredient-amount]');
            const unit = row.querySelector('[data-ingredient-unit]');
            const unknown = row.querySelector('[data-ingredient-unmeasured]');
            const current = amount.value.trim();
            const sameAmount = Math.abs(ingredientAmount(current) - measure.number) < 0.000001;
            const sameUnit = unit.value === measure.unitId;
            if (sameAmount && sameUnit) continue;
            // Do not overwrite a partially entered measure to fill its other field.
            if ((!current && unit.value && !sameUnit) || (current && !unit.value && !sameAmount)) continue;
            const currentMeasure = [current, unit.value ? unit.selectedOptions[0]?.text : ''].filter(Boolean).join(' ');
            suggestions.push({label: `${row.querySelector('[data-ingredient-name]').value.trim()} — amount`,
               before: currentMeasure || 'Amount unknown', after: proposedAmount, apply() {
                  if (unknown.checked) {
                     unknown.checked = false;
                     prepareRow(row);
                  }
                  if (!sameAmount) amount.value = measure.amount;
                  if (!sameUnit) unit.value = measure.unitId;
               }});
         }
         return suggestions;
      }

      function renderGroup(name, items) {
         if (!items.length) return;
         const group = document.createElement('fieldset');
         const legend = document.createElement('legend');
         group.className = 'recipe-review-group';
         legend.textContent = name;
         group.append(legend);
         for (const change of items) {
            const row = document.createElement('label');
            const checkbox = document.createElement('input');
            const content = document.createElement('span');
            const label = document.createElement('strong');
            const comparison = document.createElement('span');
            row.className = 'recipe-review-change';
            checkbox.type = 'checkbox';
            label.textContent = change.label;
            comparison.className = 'recipe-review-comparison';
            comparison.append(
               renderValue('Current', change.before, change.beforeStart, change.beforeEnd),
               renderValue('Suggested', change.after, change.afterStart, change.afterEnd),
            );
            content.append(label);
            if (change.image) {
               const image = document.createElement('img');
               image.src = change.image;
               image.alt = '';
               content.append(image);
            }
            content.append(comparison);
            row.append(checkbox, content);
            group.append(row);
            changes.push({...change, checkbox});
         }
         groups.append(group);
      }

      function renderValue(label, value, start, end) {
         const column = document.createElement('span');
         const heading = document.createElement('strong');
         const text = document.createElement('span');
         heading.textContent = label;
         text.className = 'recipe-review-value';
         if (value && Number.isInteger(start) && Number.isInteger(end) && start >= 0 && start < end && end <= value.length) {
            const mark = document.createElement('mark');
            mark.textContent = value.slice(start, end);
            text.append(value.slice(0, start), mark, value.slice(end));
         } else {
            text.textContent = value || 'Not entered';
         }
         column.append(heading, text);
         return column;
      }

      return {show, invalidate, snapshot};
   };
}());
