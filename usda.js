(function () {
   const nutrients = {
      serving_size: 'Serving size (g)', calories: 'Calories (kcal)', carbs: 'Carbs (g)',
      fat: 'Fat (g)', protein: 'Protein (g)', fiber: 'Fiber (g)',
   };
   const states = new WeakMap();
   const status = (widget, message) => { widget.querySelector('[data-usda-status]').textContent = message; };
   const hasVolume = food => food.ounces_cup > 0;
   const manualVolume = 'USDA did not provide a weight per cup. Enter it manually if needed.';
   const cupEstimateNote = food => {
      const source = typeof food.cup_estimate === 'string' ? food.cup_estimate.trim() : '';
      return source && hasVolume(food)
         ? `Estimated ${Number((food.ounces_cup * 28.349523125).toFixed(2))} g/cup from ${source}` : '';
   };

   function setCupEstimate(editor, food) {
      const input = editor.querySelector('[data-cup-estimate]');
      const note = editor.querySelector('[data-cup-estimate-note]');
      const text = food ? cupEstimateNote(food) : '';
      const value = text ? food.cup_estimate.trim() : '';
      if (input && input.value !== value) {
         input.value = value;
         input.dispatchEvent(new Event('input', {bubbles: true}));
      }
      if (note) {
         note.textContent = text;
         note.hidden = !text;
      }
   }

   function mount(root) {
      root.querySelectorAll('[data-usda]').forEach(widget => {
         widget.innerHTML = `
            <button class="button" type="button" data-usda-search>Search USDA FoodData Central</button>
            <label class="field" data-usda-results hidden>Choose a USDA match
               <select data-usda-choice></select>
            </label>
            <div data-usda-preview hidden>
               <p class="muted" data-usda-details></p>
               <button class="button" type="button" data-usda-copy>Copy nutrition to draft</button>
            </div>
            <p class="muted" role="status" data-usda-status></p>`;
      });
   }

   mount(document);
   const rowTemplate = document.getElementById('ingredient-row-template');
   if (rowTemplate) mount(rowTemplate.content);

   function clear(widget) {
      widget.querySelector('[data-usda-results]').hidden = true;
      widget.querySelector('[data-usda-choice]').replaceChildren();
      widget.querySelector('[data-usda-preview]').hidden = true;
      status(widget, '');
      states.delete(widget);
   }

   async function lookup(widget, params, loadingMessage, render) {
      const state = {};
      states.set(widget, state);
      status(widget, loadingMessage);
      try {
         const response = await fetch('getdata.php?' + new URLSearchParams({format: 'json', ...params}));
         const result = await response.json();
         if (states.get(widget) !== state || !widget.isConnected) return;
         if (result.error) {
            status(widget, result.error);
            return;
         }
         if (!response.ok) throw new Error();
         render(result, state);
      } catch {
         if (states.get(widget) === state && widget.isConnected)
            status(widget, 'USDA lookup failed. Try again or enter nutrition manually.');
      }
   }

   function search(widget, name) {
      clear(widget);
      if (!name.value.trim()) {
         status(widget, 'Enter an ingredient name to search USDA.');
         name.focus();
         return;
      }
      lookup(widget, {query: name.value.trim()}, 'Searching USDA…', ({foods, source}, state) => {
         if (!foods.length) {
            status(widget, 'No USDA matches found. Try a different name or enter nutrition manually.');
            return;
         }
         const choices = widget.querySelector('[data-usda-choice]');
         choices.append(new Option('Select a match', ''));
         for (const food of foods) {
            const label = [food.coverage || 'Details not checked', food.description, food.brandOwner || food.dataType, `FDC ${food.fdcId}`].filter(Boolean).join(' — ');
            choices.append(new Option(label, food.fdcId));
         }
         widget.querySelector('[data-usda-results]').hidden = false;
         status(widget, 'Choose a match to review its nutrition before copying.');
         if (source === 'local' && document.querySelector('[data-qwen-usda]'))
            suggest(widget, name.value.trim(), choices, state);
      });
   }

   async function suggest(widget, name, choices, state) {
      const row = widget.closest('[data-ingredient-row]');
      const form = widget.closest('form');
      const context = () => ({
         name: row ? form.elements.name.value : '',
         instructions: row ? document.getElementById('instructions-editor').innerText : '',
         lines: [{name, amount: row?.querySelector('[data-ingredient-amount]').value || '',
            unit: row?.querySelector('[data-ingredient-unit]').selectedOptions[0]?.text || '',
            comment: row?.querySelector('[name$="[comment]"]').value || ''}],
      });
      const original = context();
      const current = () => widget.isConnected && states.get(widget) === state && !choices.value;
      status(widget, 'Qwen is comparing the results. You can also choose a match now.');
      try {
         const response = await fetch('matchingredients.php', {method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({...original, usdaOnly: true, recipe_token: form.elements.recipe_token.value})});
         const match = (await response.json()).matches?.[0];
         if (!current()) return;
         if (JSON.stringify(context()) !== JSON.stringify(original) || !match) throw new Error();
         const id = String(match.food?.fdcId);
         if (match.food && !match.food.serving_size) {
            status(widget, 'The suggested record has no usable serving weight. Choose a different match.');
            return;
         }
         if (match.status !== 'matched' || !Array.from(choices.options).some(item => item.value === id)) {
            status(widget, (match.reason || 'No clear match.') + ' Choose a match manually.');
            return;
         }
         choices.value = id;
         previewFood(widget, match.food, state);
         status(widget, 'Qwen suggested this USDA record. Check it before copying.');
      } catch {
         if (current()) status(widget, 'No automatic selection. Choose a USDA match to review.');
      }
   }

   function choose(widget, id) {
      const preview = widget.querySelector('[data-usda-preview]');
      preview.hidden = true;
      if (!id) {
         states.delete(widget);
         status(widget, 'Choose a match to review its nutrition before copying.');
         return;
      }
      const query = widget.closest('[data-usda-editor]').querySelector('[data-usda-name]').value;
      lookup(widget, {fdc_id: id, query}, 'Loading USDA nutrition…', ({food}, state) => {
         previewFood(widget, food, state);
         status(widget, 'Review the USDA values. Nothing has been copied yet.');
      });
   }

   function previewFood(widget, food, state) {
      const preview = widget.querySelector('[data-usda-preview]');
      const values = Object.entries(nutrients).map(([key, label]) =>
         `${label}: ${food[key] == null ? 'not available' : Number(food[key].toPrecision(5))}${food.assumed_zero === key ? ' (assumed)' : ''}`);
      const volume = hasVolume(food) ? `Weight per cup: ${Number(food.ounces_cup.toFixed(3))} oz.` : manualVolume;
      preview.querySelector('[data-usda-details]').textContent =
         `${food.description} — per serving: ${values.join('; ')}. ${volume} ${cupEstimateNote(food)}`.trim();
      state.food = food;
      preview.hidden = false;
   }

   function copy(widget, editor, food) {
      const factors = Array.from(editor.querySelectorAll('[data-usda-unit]'),
         select => Number(select.selectedOptions[0]?.dataset.factor));
      const factor = factors.reduce((product, next) => product * next, 1);
      const volume = hasVolume(food) && factor > 0 ? food.ounces_cup / factor : null;
      const weight = editor.querySelector('[data-ingredient-nutrient="ounces_cup"]');
      const keepWeight = weight.disabled || (food.cup_estimate && Number(weight.value) > 0
         && !editor.querySelector('[data-cup-estimate]')?.value);
      const changed = [];
      for (const key of [...Object.keys(nutrients), 'ounces_cup']) {
         if (key === 'ounces_cup' && keepWeight) continue;
         const field = editor.querySelector(`[data-ingredient-nutrient="${key}"]`);
         const value = key === 'ounces_cup' ? volume : food[key];
         field.value = value == null ? '' : Number(value.toPrecision(5));
         changed.push(field);
      }
      changed.forEach(field => field.dispatchEvent(new Event('input', {bubbles: true})));
      if (!keepWeight) setCupEstimate(editor, volume !== null ? food : null);
      const volumeNote = keepWeight ? 'Kept your existing weight.' : !hasVolume(food) ? `Conversion cleared. ${manualVolume}`
         : volume === null ? 'Conversion cleared. Enter it manually for the selected units.' : '';
      status(widget, ['Nutrition copied to the draft. Review it before saving.', volumeNote].filter(Boolean).join(' '));
   }

   document.addEventListener('click', event => {
      const button = event.target.closest('[data-usda-search], [data-usda-copy]');
      if (!button) return;
      const widget = button.closest('[data-usda]');
      const editor = widget.closest('[data-usda-editor]');
      if (button.matches('[data-usda-search]')) {
         search(widget, editor.querySelector('[data-usda-name]'));
      } else {
         const food = states.get(widget)?.food;
         if (food && !button.matches(':disabled')) copy(widget, editor, food);
      }
   });

   document.addEventListener('change', event => {
      if (event.target.matches('[data-usda-choice]')) choose(event.target.closest('[data-usda]'), event.target.value);
      if (event.target.matches('[data-usda-unit]')) setCupEstimate(event.target.closest('[data-usda-editor]'), null);
   });
   document.addEventListener('input', event => {
      const editor = event.target.closest('[data-usda-editor]');
      if (editor && event.target.matches('[data-ingredient-nutrient="ounces_cup"]')) setCupEstimate(editor, null);
      if (!event.target.matches('[data-usda-name]')) return;
      const widget = editor.querySelector('[data-usda]');
      if (widget) clear(widget);
      if (!editor.matches('[data-ingredient-row]')) setCupEstimate(editor, null);
   });
}());
