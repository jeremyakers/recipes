(function () {
   const details = {name: 'Name', servings: 'Servings', time: 'Time (minutes)'};
   const nutrition = {calories: 'Calories', carbs: 'Carbs (g)', fat: 'Fat (g)', protein: 'Protein (g)',
      fiber: 'Fiber (g)', ed: 'Energy density (kcal/g)'};

   window.setupRecipeReview = function ({
      form, rows, savedRows, editor, source, start, status, clean, nameKey, decimal, ingredientAmount, importedMeasure,
      addIngredient, replaceIngredient, prepareRow, setCategory, afterApply, resolveIngredientName,
   }) {
      const panel = document.getElementById('recipe-review');
      const groups = document.getElementById('recipe-review-groups');
      const applySelected = document.getElementById('recipe-review-apply-selected');
      const staleMessage = 'The draft or import changed. Run review again to see updated suggestions.';
      let changes = [];
      let reviewedDraft = null;
      let ingredientSource;
      let ready;

      function snapshot() {
         return JSON.stringify([
            editor.hidden ? source.value : editor.innerHTML,
            Array.from(form.elements).filter(field => field.name !== 'pdf_reviewed' && !field.closest('#batch-scale') && field.matches('input:not([type=file]), select, textarea'))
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

      function apply(save) {
         checkDraft();
         if (reviewedDraft === null) return;
         const selected = changes.filter(chosen);
         if (!selected.length && !save) return;
         const targets = new Set();
         for (const change of selected) {
            const target = change.choice ? change.nearby[change.choice.value] : change.target;
            if (!target) continue;
            if (targets.has(target)) {
               const conflict = document.getElementById('review-conflict');
               conflict.textContent = `Choose just one change for ${rowDetails(target).name}, then try again. Nothing was applied.`;
               conflict.focus();
               return;
            }
            targets.add(target);
         }
         invalidate(false);
         // Edits to the instructions use positions in the original draft.
         selected.filter(change => change.text).reverse().forEach(change => change.apply());
         selected.filter(change => !change.text).forEach(change => change.apply(change.choice?.value));
         status.textContent = `${selected.length} change${selected.length === 1 ? '' : 's'} applied. ` +
            (save ? 'Working out nutrition and weights, then saving…' : 'Check the recipe below, then tap Save recipe.');
         status.scrollIntoView({block: 'nearest'});
         afterApply(save);
      }

      function chosen(change) {
         return change.choice ? change.choice.value !== 'keep' : change.checkbox.checked;
      }

      function setSelection(checked) {
         changes.forEach(change => {
            if (change.choice) {
               if (!checked) {
                  change.choice.value = 'keep';
                  change.choice.dispatchEvent(new Event('change'));
               }
            } else change.checkbox.checked = checked;
         });
         updateSelection();
      }

      function updateSelection() {
         document.getElementById('review-conflict').textContent = '';
         const count = changes.filter(chosen).length;
         applySelected.disabled = count === 0;
         applySelected.textContent = `Apply ${count} to draft`;
         if (saveSelected) saveSelected.textContent = count ? `Use ${count === 1 ? 'this change' : `these ${count} changes`} and save` : 'Save as reviewed';
      }
      document.getElementById('recipe-review-select-all').addEventListener('click', () => setSelection(true));
      document.getElementById('recipe-review-select-none').addEventListener('click', () => setSelection(false));
      const saveSelected = document.getElementById('recipe-review-save');
      saveSelected?.addEventListener('click', () => apply(true));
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
            recipeDetails.splice(1, 0, {label: 'Category', optional: true, before: category.selectedOptions[0]?.text,
               after: option.text, apply: () => setCategory(option.value)});

         const instructions = clean(recipe.instructions);
         const textChanges = window.recipeTextChanges(editor, source, instructions, recipe.lines)
            .map(change => ({...change, text: true, optional: changesNumber(change)}));
         const photos = images.filter(image => !image.dispatched).map(image => ({
            label: image.label, before: 'Not attached', after: 'Attach photo · Home only',
            image: image.url, apply: image.attach,
         }));
         renderCurrentIngredients();
         ready = document.createElement('details');
         ready.className = 'recipe-review-ready';
         renderGroup('Suggested ingredient changes', ingredientChanges(recipe.lines));
         renderGroup('Recipe details', recipeDetails);
         renderGroup('Nutrition per serving', scalarChanges(recipe, nutrition, pasted));
         renderGroup('Instructions', textChanges);
         const instructionGroup = groups.querySelector('[data-group="Instructions"]') || ready.querySelector('[data-group="Instructions"]');
         if (instructionGroup) {
            const context = document.createElement('details');
            const summary = document.createElement('summary');
            summary.textContent = 'Compare full instructions';
            const comparison = document.createElement('div');
            comparison.className = 'recipe-review-comparison';
            comparison.append(renderValue('Current', editor.hidden ? source.value : editor.innerText),
               renderValue('Source', instructions));
            context.append(summary, comparison);
            instructionGroup.querySelector('legend').after(context);
         }
         renderGroup('Photos', photos);
         const readyCount = ready.querySelectorAll('.recipe-review-change').length;
         if (readyCount) {
            const summary = document.createElement('summary');
            summary.textContent = `${readyCount} change${readyCount === 1 ? '' : 's'} ready to use: ` +
               Array.from(ready.children, group => `${group.dataset.group.toLowerCase()} (${group.querySelectorAll('.recipe-review-change').length})`).join(', ');
            ready.prepend(summary);
            groups.append(ready);
         }
         for (const control of panel.querySelectorAll('#review-guide, #review-selection')) control.hidden = !changes.length;
         panel.querySelector('.recipe-review-apply').hidden = !changes.length && !saveSelected;
         applySelected.hidden = !changes.length;
         reviewedDraft = draft;
         updateSelection();
         panel.hidden = false;
         document.getElementById('recipe-review-heading').focus();
         const undecided = changes.length - readyCount;
         status.textContent = changes.length ? `${readyCount} change${readyCount === 1 ? '' : 's'} ready.` + (undecided ? ` ${undecided} optional.` : '')
            : 'Nothing to change. The saved recipe already matches.';
      }

      function rowDetails(row) {
         const unit = row.querySelector('[data-ingredient-unit]');
         const amount = row.querySelector('[data-ingredient-amount]').value.trim();
         return {
            name: row.querySelector('[data-ingredient-name]').value.trim(),
            measure: row.querySelector('[data-ingredient-unmeasured]').checked ? 'Amount unknown'
               : formatMeasure(amount, unit.value ? unit.selectedOptions[0].text : '') || 'Amount unknown',
            note: row.querySelector('[data-ingredient-comment]').value.trim(),
         };
      }

      // A readable number the cook saved may be deliberate; a garbled one is a scan error.
      function changesNumber({before, after}) {
         if (!before || !after || /[^\s\d]\/\d|\d\/(?!\d)|\d{2}\/\d|\d,\d(?!\d\d)/.test(before.replace(/\b(?:and|or)\/or\b/g, ''))) return false;
         const numbers = text => (text.normalize('NFKD').replace(/⁄/g, '/').match(/\d+(?:[.\/]\d+)?/g) || []).join(' ');
         return numbers(before) !== '' && numbers(before) !== numbers(after);
      }

      function renderCurrentIngredients() {
         const current = document.getElementById('review-current');
         const list = current.querySelector('ul');
         list.replaceChildren();
         const named = Array.from(rows.children).filter(row => row.querySelector('[data-ingredient-name]').value.trim());
         const unchanged = named.length === savedRows.length && named.every((row, i) => {
            const saved = savedRows[i];
            const value = field => row.querySelector(`[data-ingredient-${field}]`).value.trim();
            return saved.name === value('name') && String(saved.amount) === value('amount')
               && String(saved.unit) === value('unit') && (saved.comment || '').trim() === value('comment')
               && Boolean(saved.unmeasured) === row.querySelector('[data-ingredient-unmeasured]').checked;
         });
         ingredientSource = unchanged ? 'Saved recipe' : 'Unsaved draft';
         for (const row of named) {
            const {name, measure, note} = rowDetails(row);
            const item = document.createElement('li');
            const quantity = document.createElement('strong');
            quantity.textContent = measure;
            item.append(name, quantity);
            if (note) {
               const comment = document.createElement('small');
               comment.textContent = note;
               item.append(comment);
            }
            list.append(item);
         }
         current.querySelector('summary').textContent = `${ingredientSource} · ${named.length} ingredient${named.length === 1 ? '' : 's'}`;
         current.hidden = !named.length;
         current.open = false;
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
               if (key === 'time' && decimal(before) > 0) {
                  const inStep = isStepTime(number, recipe.instructions, pasted);
                  // An estimate only questions a saved time that is shorter than one printed step.
                  if (recipe.estimated_minutes ? !inStep || number < decimal(before) : inStep) continue;
               }
            }
            items.push({label, before, after, optional: key !== 'name' && decimal(before) > 0, apply: () => { field.value = after; }});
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
            const proposedAmount = measure.measured ? formatMeasure(measure.amount, measure.unit) : 'Amount unknown';
            const imported = {name, measure: proposedAmount, note: measure.comment};
            const matches = existing.get(key);
            if (!matches) {
               if (sameFood(name, measure)) continue;
               const saved = resolveIngredientName(name);
               const nearby = relatedRows(key, existing);
               suggestions.push({label: nearby.length ? 'Similar ingredient' : `Add ${name}`, ingredient: true, saved, nearby,
                  current: nearby.map(rowDetails), imported,
                  apply(value) {
                     if (!nearby.length || value === 'add') addIngredient(name, measure);
                     else replaceIngredient(nearby[value], name, measure);
                  }});
               continue;
            }
            if (matches.length !== 1) continue;
            const [row] = matches;
            const details = rowDetails(row);
            const note = window.slicedNote(name, details.name, details.note);
            if (note !== details.note) {
               suggestions.push({label: `${details.name} — add preparation note`, ingredient: true,
                  saved: resolveIngredientName(details.name), noteOnly: true,
                  current: [details], imported: {...imported, note: 'sliced'},
                  apply() { row.querySelector('[data-ingredient-comment]').value = note; }});
            }
            if (!measure.measured) continue;
            const amount = row.querySelector('[data-ingredient-amount]');
            const unit = row.querySelector('[data-ingredient-unit]');
            const unknown = row.querySelector('[data-ingredient-unmeasured]');
            const current = amount.value.trim();
            // An inferred batch is never a correction to a user's measurement.
            if (measure.assumed && (current || unit.value)) continue;
            const sameAmount = Math.abs(ingredientAmount(current) - measure.number) < 0.000001;
            const sameUnit = unit.value === measure.unitId;
            const rangeNote = line.range && measure.comment.split(' — ').find(part => part.startsWith('Range: '));
            const addRange = rangeNote && !details.note.includes(rangeNote);
            if (sameAmount && sameUnit && !addRange) continue;
            // Do not overwrite a partially entered measure to fill its other field.
            if ((!current && unit.value && !sameUnit) || (current && !unit.value && !sameAmount)) continue;
            const rowName = row.querySelector('[data-ingredient-name]').value.trim();
            const action = sameAmount && sameUnit ? 'add range note' : addRange ? 'change amount and add range' : 'change amount';
            suggestions.push({label: `${rowName} — ${action}`, ingredient: true, saved: resolveIngredientName(rowName), inRecipe: !addRange,
               optional: Boolean(current) && !(sameAmount && sameUnit),
               current: [rowDetails(row)], imported, target: row, apply() {
                  if (unknown.checked) {
                     unknown.checked = false;
                     prepareRow(row);
                  }
                  if (!sameAmount) amount.value = measure.amount;
                  if (!sameUnit) unit.value = measure.unitId;
                  if (measure.assumed || addRange) {
                     const note = row.querySelector('[data-ingredient-comment]');
                     const extra = measure.assumed ? 'Assumed full batch' : rangeNote;
                     if (!note.value.includes(extra))
                        note.value = [note.value.trim(), extra].filter(Boolean).join(' — ');
                  }
               }});
         }
         return suggestions;
      }

      // "Onions, raw" noted "finely chopped" is already "Onions, finely chopped" in the same amount.
      function sameFood(name, measure) {
         const words = text => window.recipeIngredientKey(text.replace(/[,;()]|\braw\b/gi, ' ')).split(' ');
         const prepared = measure.comment.split(/[\s,;()—]+/).flatMap(words);
         return Array.from(rows.children).some(row => {
            const saved = ['name', 'comment'].map(field => row.querySelector(`[data-ingredient-${field}]`).value);
            const have = words(saved[0]).concat(saved[1].split(/[\s,;()—]+/).flatMap(words));
            return measure.measured && row.querySelector('[data-ingredient-unit]').value === measure.unitId
               && Math.abs(ingredientAmount(row.querySelector('[data-ingredient-amount]').value.trim()) - measure.number) < 0.000001
               && words(saved[0]).every(word => words(name).includes(word)) && words(name).every(word => words(saved[0]).includes(word) || (have.includes(word) && prepared.includes(word)));
         });
      }

      // Point out likely substitutions, without silently treating them as equivalent.
      function relatedRows(key, existing) {
         const tokens = value => value.replace(/\bskim\b/g, 'nonfat').split(' ');
         const terms = tokens(key);
         const nearby = [];
         for (const [other, entries] of existing) {
            const words = tokens(other);
            const common = terms.filter(word => words.includes(word));
            if (common.length < 2 || common.length < Math.max(terms.length, words.length) * 0.65) continue;
            nearby.push(...entries);
         }
         return nearby;
      }

      function ingredientColumn(title, entries) {
         const column = document.createElement('span');
         const heading = document.createElement('strong');
         heading.textContent = title;
         column.append(heading);
         if (!entries.length) column.append('Not listed');
         for (const entry of entries) {
            const line = document.createElement('span');
            line.className = 'review-food';
            const amount = document.createElement('b');
            amount.textContent = entry.measure;
            line.append(entry.name, amount);
            if (entry.note) {
               const note = document.createElement('small');
               note.textContent = entry.note;
               line.append(note);
            }
            column.append(line);
         }
         return column;
      }

      // Safe changes start ticked and folded away; what is left on show is a real choice.
      function renderGroup(name, items) {
         const choice = change => change.optional || change.nearby?.length;
         renderChanges(groups, name, items.filter(choice), false);
         renderChanges(ready, name, items.filter(change => !choice(change)), true);
      }

      function renderChanges(target, name, items, ticked) {
         if (!items.length) return;
         const group = document.createElement('fieldset');
         const legend = document.createElement('legend');
         group.className = 'recipe-review-group';
         group.dataset.group = name;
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
            checkbox.checked = ticked;
            label.textContent = change.label;
            if (change.text && change.before && change.after) {
               const from = change.before.slice(change.beforeStart, change.beforeEnd);
               const to = change.after.slice(change.afterStart, change.afterEnd);
               if (from && to && from.length + to.length < 40)
                  label.textContent += `: “${from}” → “${to}”`;
            }
            comparison.className = 'recipe-review-comparison';
            if (change.ingredient) {
               comparison.classList.add('review-food-comparison');
               if (change.current.length) comparison.append(ingredientColumn(ingredientSource, change.current));
               comparison.append(ingredientColumn('Imported recipe', [change.imported]));
               if (change.current.length === 1 && change.nearby?.length) {
                  const same = change.current[0].measure === change.imported.measure;
                  label.textContent = same && change.imported.measure !== 'Amount unknown'
                     ? 'Same amount · different description' : 'Similar ingredient';
               }
            } else comparison.append(
               renderValue('Current', change.before, change.beforeStart, change.beforeEnd),
               renderValue('Suggested', change.after, change.afterStart, change.afterEnd),
            );
            content.append(label);
            content.append(comparison);
            if (change.ingredient) {
               const note = document.createElement('span');
               note.className = 'recipe-review-ingredient-status';
               if (change.saved) note.classList.add('recipe-review-existing');
               note.textContent = change.noteOnly ? 'Same ingredient. Only the preparation note changes.'
                  : (change.inRecipe ? 'Only the amount changes. ' : '') + (change.saved
                  ? `Uses “${change.saved}” from your ingredient library.`
                  : 'New to your ingredient library. Created only if added and saved.');
               content.append(note);
            }
            if (change.image) {
               const image = document.createElement('img');
               image.src = change.image;
               image.alt = '';
               content.append(image);
            }
            if (change.nearby?.length) {
               const choice = document.createElement('select');
               choice.setAttribute('aria-label', `What to do with ${change.imported.name}`);
               choice.add(new Option('Keep existing', 'keep'));
               change.nearby.forEach((entry, index) => {
                  const label = change.nearby.length === 1 ? 'Replace existing' : `Replace ${rowDetails(entry).name}`;
                  choice.add(new Option(label, String(index)));
               });
               choice.add(new Option('Add separately', 'add'));
               const effect = document.createElement('small');
               const describe = () => {
                  effect.textContent = choice.value === 'keep' ? `Keep ${change.current.map(item => item.name).join(' and ')} unchanged.`
                     : choice.value === 'add' ? 'Both ingredients will count toward nutrition.'
                     : `Replace ${change.current[choice.value].name} with ${change.imported.name}.`;
               };
               choice.addEventListener('change', describe);
               describe();
               row.classList.add('review-overlap');
               row.append(content, choice, effect);
               changes.push({...change, choice});
            } else {
               row.append(checkbox, content);
               changes.push({...change, checkbox});
            }
            group.append(row);
         }
         target.append(group);
      }

      function formatMeasure(amount, unit) {
         const quantity = ingredientAmount(amount);
         if (quantity > 0 && quantity <= 1) unit = ({cups: 'cup', lbs: 'lb'})[unit] || unit;
         return [amount, unit].filter(Boolean).join(' ');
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
