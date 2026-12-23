window.setupRecipeMatches = function ({rows, form, ingredientsByName, units, nutrients, decimal, ingredientAmount, instructions, pending = new Set(), onSettled = () => {}}) {
   const start = document.getElementById('match-ingredients');
   const status = document.getElementById('ingredient-match-status');
   const review = document.getElementById('ingredient-match-review');
   const heading = document.getElementById('ingredient-match-heading');
   const list = document.getElementById('ingredient-match-results');
   const all = document.getElementById('ingredient-match-apply-all');
   const key = name => name.trim().toLowerCase();
   const context = () => ({name: form.elements.name.value.trim(), instructions: instructions().trim()});
   const input = (row, field) => row.querySelector(`[data-ingredient-${field}]`);
   const nutrition = row => Object.fromEntries(Array.from(row.querySelectorAll('[data-ingredient-nutrient]'),
      field => [field.dataset.ingredientNutrient, field]));
   const completion = row => row.querySelector('[data-complete-existing]');
   const blankExisting = ingredient => ingredient && decimal(ingredient.recipe) === 0 && decimal(ingredient.serving_size) <= 0 &&
      nutrients.every(field => decimal(ingredient[field]) === 0);
   const libraryNotice = 'Saving this recipe will fill in this ingredient in the shared library.';
   const snapshot = row => ({
      line: {
         name: input(row, 'name').value.trim(),
         amount: input(row, 'amount').value.trim(),
         unit: units.get(input(row, 'unit').value)?.sname ?? '',
         comment: input(row, 'comment').value,
      },
      unitId: input(row, 'unit').value,
      unknown: input(row, 'unmeasured').checked,
      complete: completion(row)?.checked ?? false,
      cupEstimate: row.querySelector('[data-cup-estimate]')?.value ?? '',
      values: Object.fromEntries(Object.entries(nutrition(row)).map(([field, control]) => [field, control.value])),
   });
   const libraryWeight = (row, field) => row.querySelector(`[data-library-weight="${field}"]`);
   // A library food with nutrition whose missing weight stops it being counted.
   function needsWeight(row) {
      const draft = snapshot(row);
      const exact = ingredientsByName.get(key(draft.line.name));
      return Boolean(exact) && Number(exact.recipe) === 0 && !blankExisting(exact) && !libraryWeight(row, 'size').value &&
         !libraryWeight(row, 'ounces_cup').value && conversionWarning({draft}, exact, true).startsWith('Weight per');
   }
   const requestLine = item => needsWeight(item.row) ? {...item.draft.line, weightOnly: true} : item.draft.line;
   const changed = 'Draft changed. Match again to get an updated suggestion.';
   const displayNumber = new Intl.NumberFormat(undefined, {maximumSignificantDigits: 4});
   const labels = {
      serving_size: 'Serving size (g)', calories: 'Calories', carbs: 'Carbs (g)', fat: 'Fat (g)',
      protein: 'Protein (g)', fiber: 'Fiber (g)', ounces_cup: 'Weight per cup (oz)', size: 'Weight per item (oz)',
   };
   const cupEstimateNote = food => {
      const source = typeof food.cup_estimate === 'string' ? food.cup_estimate.trim() : '';
      return source && decimal(food.ounces_cup) > 0
         ? `Estimated ${Number((decimal(food.ounces_cup) * 28.349523125).toFixed(2))} g/cup from ${source}` : '';
   };
   let items = [];
   let requestContext;
   let generation = 0;

   function conversionWarning(item, data, existing) {
      const {unitId, unknown, line} = item.draft;
      const unit = units.get(unitId);
      const amount = ingredientAmount(line.amount);
      if (unknown || !Number.isFinite(amount) || amount <= 0 || !unit) return 'Amount or unit is unknown.';
      if (decimal(unit.in_cup) > 0)
         return decimal(data.ounces_cup) > 0 ? '' : 'Weight per cup is unknown.';
      const multiplier = decimal(unit.multiplier);
      if (multiplier === 0)
         return decimal(data.size) > 0 && (!existing || decimal(data.units) > 0) ? '' : 'Weight per item is unknown.';
      return multiplier > 0 ? '' : 'Weight conversion is unknown.';
   }

   function proposal(item) {
      if (item.applied) return {label: 'Applied', message: ['Applied to the draft.',
         item.appliedToLibrary && completion(item.row)?.checked ? libraryNotice : ''].filter(Boolean).join(' ')};
      if (item.stale) return {label: 'Match again', message: changed};
      const {match, draft} = item;
      const exact = ingredientsByName.get(key(draft.line.name));
      if (match.status === 'recipe' || Number(exact?.recipe) > 0)
         return {label: 'Recipe reference · review manually', needsReview: true,
            message: 'Check which recipe this refers to. No USDA nutrition will be applied.'};
      const complete = blankExisting(exact);
      if (match.status === 'weight') {
         const field = decimal(units.get(draft.unitId)?.in_cup) > 0 ? 'ounces_cup' : 'size';
         const value = decimal(match.food?.[field]);
         if (!(value > 0)) return {label: 'Existing · weight unknown', needsReview: true, message: 'Enter its weight in the ingredient library.'};
         const itemEstimate = field === 'size' ? match.food.size_note || '' : '';
         return {weight: {[field]: Number(value.toPrecision(5)), cup_estimate: field === 'size' ? '' : match.food.cup_estimate || ''},
            itemEstimate, estimateNote: itemEstimate || cupEstimateNote(match.food), confident: true,
            message: `Existing ingredient. Saving adds this missing weight to the shared library: ${labels[field]} ${displayNumber.format(value)}.`};
      }
      if (exact && !complete) {
         const pendingWeight = libraryWeight(item.row, 'size').value || libraryWeight(item.row, 'ounces_cup').value;
         const warning = pendingWeight ? '' : conversionWarning(item, exact, true);
         return {label: warning ? 'Existing · check measure' : 'Existing', needsReview: Boolean(warning), message: [
            'Already in your ingredient list. No changes suggested.', warning].filter(Boolean).join(' ')};
      }
      if (item.lookupMessage) return {label: 'Needs review', message: item.lookupMessage};
      const replacement = !item.choice && typeof match.existing === 'string' ? match.existing : '';
      const existing = replacement && ingredientsByName.get(key(replacement));
      if (existing && !blankExisting(existing)) {
         if (Number(existing.recipe) > 0)
            return {label: 'Recipe reference · review manually', needsReview: true,
               message: `The suggested name “${existing.name}” refers to a recipe. No USDA nutrition will be applied.`};
         if (draft.complete || Object.values(draft.values).some(value => value !== ''))
            return {label: 'Nutrition kept', message: `Suggested existing ingredient: ${existing.name}. Reusing it would discard entered nutrition, so nothing will change.`};
         if (Array.from(rows.children).some(row => row !== item.row && key(input(row, 'name').value) === key(existing.name)))
            return {label: 'Already on another row', message: `Suggested existing ingredient: ${existing.name}. It is already on another row.`};
         const warning = conversionWarning(item, existing, true);
         return {
            name: existing.name,
            candidate: existing.name,
            message: [`Reuse existing ingredient “${existing.name}”.`, warning].filter(Boolean).join(' '),
            confident: match.status === 'existing' && !warning,
         };
      }
      const food = item.choice ? item.food : match.food;
      if (!food) return {label: match.status === 'review' ? 'Needs review · uncertain food' : 'No match', needsReview: true,
         message: 'No nutrition selected. Choose a candidate if available, or edit the ingredient manually.'};
      const {values} = draft;
      const fills = {};
      const providedServing = decimal(food.serving_size);
      const serving = values.serving_size === '' ? providedServing : decimal(values.serving_size);
      if (serving > 0 && providedServing > 0) {
         if (values.serving_size === '') fills.serving_size = providedServing;
         for (const nutrient of nutrients) {
            const value = decimal(food[nutrient]) * (serving / providedServing);
            if (values[nutrient] === '' && Number.isFinite(value) && value >= 0)
               fills[nutrient] = Number(value.toPrecision(5));
         }
      }
      const measure = {...values};
      for (const field of ['size', 'ounces_cup']) {
         const value = decimal(food[field]);
         if (complete && decimal(exact[field]) > 0)
            measure[field] = exact[field];
         else if (values[field] === '' && value > 0)
            measure[field] = fills[field] = Number(value.toPrecision(5));
      }
      if (complete) measure.units = exact.units;
      const estimate = fills.ounces_cup > 0 && !(fills.size > 0) ? cupEstimateNote(food) : '';
      const itemEstimate = fills.size > 0 && typeof food.size_note === 'string' ? food.size_note : '';
      const weight = conversionWarning(item, measure, complete);
      const servingWarning = serving > 0 && providedServing > 0 ? '' : 'Cannot scale nutrition without a valid serving size.';
      const missing = nutrients.filter(field => values[field] === '' && !(field in fills));
      const amounts = Object.entries(fills).map(([field, value]) =>
         `${labels[field]}: ${displayNumber.format(value)}${food.assumed_zero === field ? ' (assumed)' : ''}`);
      const checkbox = complete ? completion(item.row) : null;
      const canComplete = checkbox && !checkbox.disabled && serving > 0 &&
         nutrients.some(field => values[field].trim() !== '' || field in fills);
      const canFill = amounts.length && (!complete || canComplete);
      const issue = weight || servingWarning || (missing.length ? 'Missing nutrition' : '');
      return {
         label: issue ? `Needs review · ${issue}` : undefined,
         needsReview: Boolean(issue) || Boolean(item.choice) || match.status !== 'matched',
         candidate: food.description,
         complete,
         fills: canFill ? fills : null,
         cupEstimate: fills.ounces_cup > 0 && cupEstimateNote(food) ? food.cup_estimate.trim() : '',
         itemEstimate,
         nutritionEstimate: Boolean(food.nutrition_estimate),
         estimateNote: itemEstimate || estimate,
         message: [
            canFill ? `Fill empty fields: ${amounts.join('; ')}.` : 'No empty fields can be filled.',
            complete ? (canComplete ? libraryNotice : 'Review the serving size and nutrition in the ingredient row before updating the library.') : '',
            weight, servingWarning,
            missing.length ? `Still missing: ${missing.map(field => labels[field]).join(', ')}. Enter them manually if known; blanks save as zero.` : '',
         ].filter(Boolean).join(' '),
         confident: match.status === 'matched' && !item.choice && !weight && !servingWarning && !missing.length,
      };
   }

   function refresh() {
      if (!items.length) return;
      const contextChanged = JSON.stringify(context()) !== requestContext;
      let confident = false;
      for (const item of items) {
         if (!item.applied && !item.stale)
            item.stale = contextChanged || item.row.parentElement !== rows ||
               JSON.stringify(snapshot(item.row)) !== item.original;
         if (!item.controls) continue;
         const {summary, badge, apply, choice, reason} = item.controls;
         if (reason) reason.hidden = Boolean(item.choice);
         const plan = proposal(item);
         const headline = [plan.label || (plan.confident ? 'Confident match' : 'Needs review'),
            plan.candidate, plan.estimateNote].filter(Boolean).join(' · ');
         if (badge.textContent !== headline) badge.textContent = headline;
         if (summary.textContent !== plan.message) summary.textContent = plan.message;
         apply.hidden = !plan.name && !plan.fills && !plan.weight;
         if (choice) choice.disabled = item.stale || item.applied;
         if (!apply.hidden && plan.confident) confident = true;
      }
      all.disabled = !confident;
   }

   function addNote(row, note, marker = note) {
      const comment = input(row, 'comment');
      const value = [comment.value.trim(), note].filter(Boolean).join(' — ');
      if (note && !comment.value.includes(marker) && value.length <= 255) comment.value = value;
   }

   // The page gives no amount in its list, but its directions state one.
   function applyMeasure(item) {
      const {measure} = item.match;
      const unit = Array.from(units.values()).find(unit => unit.sname === measure?.unit);
      if (!unit || !(ingredientAmount(String(measure.amount)) > 0) || !item.draft.unknown) return;
      const unknown = input(item.row, 'unmeasured');
      unknown.checked = false;
      unknown.dispatchEvent(new Event('change', {bubbles: true}));
      input(item.row, 'amount').value = measure.amount;
      input(item.row, 'unit').value = unit.id;
      addNote(item.row, measure.note);
      item.draft = snapshot(item.row);
      item.original = JSON.stringify(item.draft);
      item.stale = false; // The change event above saw the row half filled.
   }

   function apply(item, confidentOnly = false, skipLibrary = false) {
      const plan = proposal(item);
      if ((!plan.name && !plan.fills && !plan.weight) || (confidentOnly && !plan.confident) || (skipLibrary && plan.complete)) return false;
      item.applied = true;
      item.appliedToLibrary = plan.complete;
      if (plan.name) {
         const name = input(item.row, 'name');
         name.value = plan.name;
         name.dispatchEvent(new Event('input', {bubbles: true}));
      } else if (plan.weight) {
         for (const [field, value] of Object.entries(plan.weight)) libraryWeight(item.row, field).value = value;
         addNote(item.row, plan.itemEstimate, 'Estimated weight:');
         input(item.row, 'comment').dispatchEvent(new Event('input', {bubbles: true}));
      } else {
         if (plan.complete) {
            const checkbox = completion(item.row);
            checkbox.checked = true;
            checkbox.dispatchEvent(new Event('change', {bubbles: true}));
         }
         const fields = nutrition(item.row);
         for (const [field, value] of Object.entries(plan.fills)) fields[field].value = value;
         addNote(item.row, plan.itemEstimate, 'Estimated weight:');
         if (plan.nutritionEstimate) addNote(item.row, 'Estimated nutrition');
         fields[Object.keys(plan.fills)[0]].dispatchEvent(new Event('input', {bubbles: true}));
         const estimate = item.row.querySelector('[data-cup-estimate]');
         if (estimate && plan.fills.ounces_cup > 0) {
            estimate.value = plan.cupEstimate || '';
            estimate.dispatchEvent(new Event('input', {bubbles: true}));
         }
      }
      return true;
   }

   async function choose(item, id) {
      refresh();
      if (item.stale || item.applied) return;
      item.choice = id;
      item.food = null;
      item.lookupMessage = id ? 'Loading USDA nutrition…' : '';
      const lookup = item.lookup = {};
      refresh();
      if (!id) return;
      try {
         const response = await fetch('getdata.php?' + new URLSearchParams({format: 'json', fdc_id: id, query:item.draft.line.name}));
         const result = await response.json();
         if (item.lookup !== lookup || !items.includes(item)) return;
         if (!response.ok || !result.food) throw new Error(result?.error || 'Could not load USDA nutrition.');
         item.food = result.food;
         item.lookupMessage = '';
      } catch (error) {
         if (item.lookup !== lookup || !items.includes(item)) return;
         item.lookupMessage = error.message || 'Could not load USDA nutrition.';
      }
      refresh();
   }

   function show(item) {
      const {match, draft} = item;
      const entry = document.createElement('li');
      const details = document.createElement('details');
      const disclosure = document.createElement('summary');
      const title = document.createElement('strong');
      const badge = document.createElement('span');
      badge.className = 'muted ingredient-match-label';
      title.textContent = [draft.line.name, [draft.line.amount, draft.line.unit].filter(Boolean).join(' ')]
         .filter(Boolean).join(' — ');
      disclosure.append(title, badge);
      details.append(disclosure);
      let reason;
      if (match.reason) {
         reason = document.createElement('p');
         reason.textContent = match.reason;
         details.append(reason);
      }
      let choice;
      const choices = Array.isArray(match.choices) ? match.choices : [];
      const exact = ingredientsByName.get(key(draft.line.name));
      if (choices.length && match.status !== 'recipe' && (!exact || blankExisting(exact))) {
         choice = document.createElement('select');
         const optionLabel = candidate => [candidate.coverage || 'Details not checked', candidate.description, candidate.brandOwner || candidate.dataType,
            `FDC ${candidate.fdcId}`].filter(Boolean).join(' — ');
         choice.add(new Option(match.food ? `Suggested: ${optionLabel(choices.find(c => c.fdcId === match.food.fdcId) || match.food)}` :
            match.existing ? `Suggested: ${match.existing}` : 'Select a candidate', ''));
         for (const candidate of choices) {
            if (candidate.fdcId && String(candidate.fdcId) !== String(match.food?.fdcId))
               choice.add(new Option(optionLabel(candidate), candidate.fdcId));
         }
         if (choice.options.length > 1) {
            const label = document.createElement('label');
            label.className = 'field';
            label.append(`USDA candidate for ${draft.line.name}`, choice);
            details.append(label);
            choice.addEventListener('change', () => choose(item, choice.value));
         }
      }
      const summary = document.createElement('p');
      summary.setAttribute('role', 'status');
      summary.tabIndex = -1;
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'button';
      button.textContent = 'Apply match';
      button.setAttribute('aria-label', `Apply match for ${draft.line.name}`);
      button.addEventListener('click', () => {
         refresh();
         if (apply(item)) summary.focus();
      });
      const plan = proposal(item);
      details.open = plan.needsReview ?? (!plan.label && !plan.confident);
      item.controls = {summary, badge, apply: button, choice, reason};
      details.append(summary, button);
      entry.append(details);
      list.append(entry);
   }

   start.hidden = false;
   // targets: freshly imported rows to match and auto-apply; omitted for the manual, review-only run.
   async function run(targets) {
      const auto = Boolean(targets);
      const mine = ++generation;
      review.hidden = true;
      list.replaceChildren();
      const details = context();
      requestContext = JSON.stringify(details);
      items = Array.from(targets || rows.children, row => {
         const draft = snapshot(row);
         return {row, draft, original: JSON.stringify(draft)};
      }).filter(item => item.draft.line.name && item.row.parentElement === rows);
      if (!items.length) {
         if (auto) {
            targets.forEach(row => pending.delete(row));
            onSettled();
            return;
         }
         status.textContent = 'Enter an ingredient name first.';
         rows.querySelector('[data-ingredient-name]')?.focus();
         return;
      }
      const body = {recipe_token: form.elements.recipe_token.value, ...details, servings: form.elements.servings.value.trim(), lines: items.map(requestLine)};
      start.disabled = true;
      status.textContent = auto ? 'Matching imported ingredients…' : 'Looking for ingredient matches…';
      try {
         const response = await fetch('matchingredients.php', {
            method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(body),
         });
         const result = await response.json();
         if (mine !== generation) return;
         if (!response.ok) throw new Error(result?.error || 'Could not match ingredients.');
         if (!Array.isArray(result.matches) || result.matches.length !== items.length || result.matches.some(match => !match))
            throw new Error('Could not read the ingredient matches.');
         items.forEach((item, index) => {
            item.match = result.matches[index];
            if (auto) applyMeasure(item);
            show(item);
         });
         refresh();
         review.hidden = false;
         if (auto) {
            let count = 0;
            for (const item of items) if (apply(item, true, true)) count++;
            status.textContent = `${count} confident ${count === 1 ? 'match' : 'matches'} applied to imported ingredients.` +
               (count < items.length ? ' Review the rest below.' : '');
            return;
         }
         const hasBlankMatch = items.some(item => item.match.status !== 'recipe' &&
            blankExisting(ingredientsByName.get(key(item.draft.line.name))));
         status.textContent = 'Matches ready to review.' +
            (hasBlankMatch ? ' Applying nutrition to blank library ingredients updates the shared library when you save.' : '');
         if (document.activeElement === document.body || document.activeElement === start) heading.focus();
      } catch (error) {
         if (mine !== generation) return;
         items = [];
         status.textContent = `${error.message || 'Could not match ingredients.'} Your draft is unchanged.`;
      } finally {
         if (mine === generation) {
            start.disabled = false;
            if (auto) {
               targets.forEach(row => pending.delete(row));
               onSettled();
            }
         }
      }
   }

   refresh.needsWeight = needsWeight;
   refresh.recipeRows = () => items.filter(item => item.match?.status === 'recipe').map(item => item.row);
   start.addEventListener('click', () => run());
   // A later import replaces an unfinished lookup and covers its rows too.
   refresh.autoMatch = fresh => {
      // Do not resubmit a row the user changed during the previous request.
      for (const item of items) {
         if (item.stale || item.row.parentElement !== rows || JSON.stringify(snapshot(item.row)) !== item.original)
            pending.delete(item.row);
      }
      fresh.forEach(row => pending.add(row));
      return run(Array.from(pending));
   };

   all.addEventListener('click', () => {
      refresh();
      let count = 0;
      for (const item of items) if (apply(item, true)) count++;
      status.textContent = `${count} confident ${count === 1 ? 'match' : 'matches'} applied. Review the draft before saving.`;
      if (items.some(item => item.appliedToLibrary))
         status.textContent += ' Shared library updates are pending.';
      heading.focus();
   });
   form.addEventListener('input', refresh);
   form.addEventListener('change', refresh);
   return refresh;
};
