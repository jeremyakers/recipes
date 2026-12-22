(function () {
   const photo = /\[\[photo:[0-9a-f]{32}\]\]/g;
   const block = /^(?:br|div|p|li|ol|ul|h[1-6]|table|tbody|tr|td|th)$/i;
   const numbered = /^\d+[.,):]\s*/;
   const note = /^(?:yield|notes?|tips?|servings?)\b/i;
   const space = /^\s$/;
   const fractions = {
      '1/4': '¼', '1/2': '½', '3/4': '¾', '1/3': '⅓', '2/3': '⅔',
      '1/5': '⅕', '2/5': '⅖', '3/5': '⅗', '4/5': '⅘',
      '1/6': '⅙', '5/6': '⅚', '1/8': '⅛', '3/8': '⅜', '5/8': '⅝', '7/8': '⅞',
   };
   const asciiFractions = Object.fromEntries(Object.entries(fractions).map(([ascii, glyph]) => [glyph, ascii]));

   // Retain the source location of each character while ignoring line padding and
   // treating runs of whitespace (including nonbreaking spaces) as one space.
   function recipeLines(editor, source, doc) {
      const lines = [];
      const markup = !editor && /<\/?[a-z][a-z0-9]*\b[^>]*>/i.test(source.value);
      let text = '';
      let points = [];
      function endLine() {
         if (text.endsWith(' ')) {
            text = text.slice(0, -1);
            points.pop();
         }
         if (text) lines.push({text, points});
         text = '';
         points = [];
      }
      function add(char, node, start, end) {
         if (!editor && !markup && (char === '\r' || char === '\n')) {
            endLine();
         } else if (!space.test(char)) {
            text += char;
            points.push([{node, start, end}]);
         } else if (text) {
            if (!text.endsWith(' ')) {
               text += ' ';
               points.push([]);
            }
            points[points.length - 1].push({node, start, end});
         }
      }
      function addText(value, node, offset) {
         let from = 0;
         for (const marker of value.matchAll(photo)) {
            while (from < marker.index) {
               add(value[from], node, offset + from, offset + from + 1);
               from++;
            }
            from += marker[0].length;
         }
         for (; from < value.length; from++)
            add(value[from], node, offset + from, offset + from + 1);
      }
      function walk(node) {
         if (node.nodeType === 3) {
            addText(node.data, node, 0);
         } else if (node.nodeType === 1 && !node.matches('[data-recipe-photo], [contenteditable="false"]')) {
            const separate = block.test(node.tagName);
            if (separate) endLine();
            node.childNodes.forEach(walk);
            if (separate) endLine();
         }
      }
      if (editor) {
         editor.childNodes.forEach(walk);
      } else {
         // The fallback contains saved HTML, not just rendered text. Read tags
         // as boundaries without reparsing or reserializing the user's markup.
         const entity = doc.createElement('textarea');
         let from = 0;
         for (const match of source.value.matchAll(/<\/?([a-z][a-z0-9]*)\b[^>]*>|&(?:#x[\da-f]+|#\d+|[a-z][a-z0-9]*);/gi)) {
            addText(source.value.slice(from, match.index), source, from);
            from = match.index + match[0].length;
            if (match[1]) {
               if (block.test(match[1])) endLine();
            } else {
               entity.innerHTML = match[0]; // Only an entity-shaped string, never a tag.
               if (entity.value === match[0]) {
                  addText(match[0], source, match.index);
               } else {
                  for (let i = 0; i < entity.value.length; i++)
                     add(entity.value[i], source, match.index, from);
               }
            }
         }
         addText(source.value.slice(from), source, from);
      }
      endLine();
      return {lines, markup};
   }

   // Ordered matching keeps saved-only lines out of substitutions and prevents
   // a missing step from shifting every later comparison by one.
   function align(left, right, score) {
      const table = Array.from({length: left.length + 1}, () => new Uint32Array(right.length + 1));
      for (let i = left.length - 1; i >= 0; i--) {
         for (let j = right.length - 1; j >= 0; j--) {
            const weight = score(left[i], right[j]);
            table[i][j] = Math.max(table[i + 1][j], table[i][j + 1],
               weight ? weight + table[i + 1][j + 1] : 0);
         }
      }
      const pairs = [];
      for (let i = 0, j = 0; i < left.length && j < right.length;) {
         const weight = score(left[i], right[j]);
         if (weight && table[i][j] === weight + table[i + 1][j + 1]) {
            pairs.push([i++, j++]);
         } else if (table[i + 1][j] >= table[i][j + 1]) {
            i++;
         } else {
            j++;
         }
      }
      return pairs;
   }

   function lineInfo(text) {
      return {
         text,
         note: text.match(note)?.[0].toLowerCase(),
         step: text.match(numbered)?.[0].match(/^\d+/)[0],
         words: text.toLowerCase().replace(numbered, '').match(/[\p{L}\p{M}\p{N}]+/gu) || [],
      };
   }

   function lineScore(a, b, onlyLine) {
      if (a.text === b.text) return 100;
      if (a.note !== b.note) return 0;
      const words = b.words.slice();
      let shared = 0;
      for (const word of a.words) {
         const i = words.indexOf(word);
         if (i >= 0) {
            shared++;
            words.splice(i, 1);
         }
      }
      const overlap = shared / Math.max(a.words.length, b.words.length, 1);
      if (overlap >= 0.4) return 10 + Math.round(50 * overlap);
      return onlyLine || (a.step && a.step === b.step) ? 5 : 0;
   }

   function sameEdges(before, after) {
      const a = Array.from(before);
      const b = Array.from(after);
      let first = 0;
      let last = 0;
      while (first < Math.min(a.length, b.length) && a[first] === b[first]) first++;
      while (first + last < Math.min(a.length, b.length) &&
             a[a.length - last - 1] === b[b.length - last - 1]) last++;
      return [a.slice(0, first).join('').length, a.slice(a.length - last).join('').length];
   }

   function textEdits(before, after, add) {
      const tokens = text => Array.from(text.matchAll(/[\p{L}\p{M}\p{N}]+|[^\s]/gu));
      const a = tokens(before);
      const b = tokens(after);
      const pairs = align(a, b, (x, y) => x[0] === y[0] ? 1 : 0);
      const word = /^[\p{L}\p{M}\p{N}]/u;
      let ai = 0;
      let bi = 0;
      let start = 0;
      let afterStart = 0;
      for (const [i, j] of [...pairs, [a.length, b.length]]) {
         const end = a[i]?.index ?? before.length;
         const afterEnd = b[j]?.index ?? after.length;
         if (i > ai && i - ai === j - bi &&
             a.slice(ai, i).every((token, k) => word.test(token[0]) === word.test(b[bi + k][0]))) {
            // Adjacent changed words/punctuation should still have separate checkboxes.
            for (let k = 0; ai + k < i; k++) {
               const x = a[ai + k];
               const y = b[bi + k];
               add(x.index, x.index + x[0].length, y.index, y.index + y[0].length);
            }
         } else if (before.slice(start, end) !== after.slice(afterStart, afterEnd)) {
            const [first, last] = sameEdges(before.slice(start, end), after.slice(afterStart, afterEnd));
            add(start + first, end - last, afterStart + first, afterEnd - last);
         }
         if (a[i]) {
            start = end + a[i][0].length;
            afterStart = afterEnd + b[j][0].length;
         }
         ai = i + 1;
         bi = j + 1;
      }
   }

   function preview(text, start, end) {
      const from = start > 65 ? text.lastIndexOf(' ', start - 54) + 1 : 0;
      const boundary = text.indexOf(' ', end + 54);
      const to = boundary < 0 ? text.length : boundary;
      const prefix = from ? '…' : '';
      return [prefix + text.slice(from, to) + (to < text.length ? '…' : ''),
         start - from + prefix.length, end - from + prefix.length];
   }

   function recipeTextChanges(editor, source, incoming, ingredientLines = []) {
      if (typeof incoming !== 'string') return [];
      const imported = incoming.replace(photo, '').split(/\r\n?|\n/)
         .map(line => line.trim().replace(/\s+/g, ' ')).filter(Boolean);
      const ranges = ingredientLines.filter(line => line?.range);
      const quantities = ingredientLines.filter(line => line?.amount && typeof line.name === 'string');
      if (!imported.length && !quantities.length) return [];
      const rich = editor && !editor.hidden ? editor : null;
      const field = rich || source;
      const doc = field.ownerDocument;
      const {lines, markup} = recipeLines(rich, source, doc);
      if (lines.map(line => line.text).join(' ') === imported.join(' ')) {
         if (!quantities.length || !lines.length) return [];
         imported.length = 0; // Only compare quantities, not line wrapping.
      }
      const changes = [];
      const escapeText = text => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
      const notify = () => field.dispatchEvent(new Event('input', {bubbles: true}));

      // A scan can garble just the amount, such as "‘/4 teaspoon salt". Correct it
      // only when it isn't a number and exactly one imported ingredient fits.
      function garbledAmount(line) {
         const units = {cups: 'cups?|c', tbs: 'tbsp?|tablespoons?', tsp: 'tsp|teaspoons?',
            lbs: 'lbs?|pounds?', oz: 'oz|ounces?', g: 'g|grams?'};
         const words = text => (text.toLowerCase().match(/[\p{L}\p{M}\p{N}]+/gu) || []);
         const match = line.text.match(/^((?:\d+ )?)(\S{1,5}) (\p{L}+)\.? (.+)$/u);
         if (!match || /^\p{L}+$/u.test(match[2]) || !/[\/⁄\p{N}]/u.test(match[2])) return null;
         const number = /^(?:\d+|\d*\.\d+|\d+[\/⁄][1-9]\d*|\d*[¼½¾⅓⅔⅕⅖⅗⅘⅙⅚⅛⅜⅝⅞])$/u;
         // A bullet, plus sign or footnote mark next to a readable amount is fine.
         const token = match[2].replace(/^[•·*+(~-]+|[*†)]+$/g, '');
         if (token.split(/[-–—]/).every(part => number.test(part))) return null;
         const rest = words(match[4]);
         const found = quantities.filter(item => {
            const [base, ...forms] = item.name.split(',');
            const name = words(forms.length ? base : item.name);
            return units[item.unit] && new RegExp(`^(?:${units[item.unit]})$`, 'i').test(match[3]) &&
               name.length && name.every(word => rest.includes(word));
         });
         if (found.length !== 1 || found[0].range) return null;
         const amount = found[0].amount.trim();
         if (!/^(?:\d+ )?\d+\/[1-9]\d*$|^\d+(?:\.\d+)?$/.test(amount)) return null;
         return {label: 'Ingredient amount', start: 0, end: match[1].length + match[2].length,
            replacement: amount.replace(/ ?(\d+\/\d+)$/, (all, f) => fractions[f] || all)};
      }

      function ingredientRange(line) {
         if (!ranges.length) return null;
         const literal = text => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
         const glyphs = Object.values(fractions).join('');
         const number = `(?:(?:\\d+ )?\\d+/\\d+|(?:\\d+ ?)?[${glyphs}]|\\d+(?:\\.\\d+)?|\\.\\d+)`;
         const validNumber = new RegExp(`^${number}$`);
         const value = text => text.replace(/(\d*)\s*([¼½¾⅓⅔⅕⅖⅗⅘⅙⅚⅛⅜⅝⅞])/u,
            (_, whole, glyph) => (whole ? whole + ' ' : '') + asciiFractions[glyph]);
         const units = {cups: 'cups?', tbs: '(?:tbs|tbsp|tablespoons?)', tsp: '(?:tsp|teaspoons?)',
            lbs: '(?:lbs?|pounds?)', oz: '(?:oz|ounces?)', g: '(?:g|grams?)', count: ''};
         for (const ingredient of ranges) {
            const range = ingredient?.range;
            if (typeof ingredient?.name !== 'string' || typeof ingredient?.unit !== 'string' ||
                typeof range?.min !== 'string' || typeof range?.max !== 'string') continue;
            const min = value(range.min);
            const max = value(range.max);
            if (!validNumber.test(min) || !validNumber.test(max)) continue;
            const name = ingredient.name.trim().replace(/\s+/g, ' ');
            const unit = units[ingredient.unit];
            if (!name || typeof unit !== 'string') continue;
            const unitPattern = unit ? unit + ' ' : '';
            // Extraction can put a qualifier in the note instead of the name.
            const qualifier = ingredient.comment?.split(' — ')[0]?.trim();
            const prefix = qualifier && !qualifier.startsWith('Range:') ? `(?:${literal(qualifier)} )?` : '';
            const match = line.text.match(new RegExp(
               `^(${number})( to | ?[-–—] ?)(${number}) ${unitPattern}${prefix}${literal(name)}(?=$|[,;]| \\p{N}| and | then )`, 'iu'));
            if (!match || value(match[1]) !== min || value(match[3]) === max) continue;
            const replacement = asciiFractions[match[3].at(-1)] ? max.replace(/(\d+\/\d+)$/, f => fractions[f] || f) : max;
            const start = match[1].length + match[2].length;
            return {start, end: start + match[3].length, replacement};
         }
         return null;
      }

      function addChange(label, beforeText, start, end, afterText, nextStart, nextEnd, apply) {
         const [before, beforeStart, beforeEnd] = preview(beforeText, start, end);
         const [after, afterStart, afterEnd] = preview(afterText, nextStart, nextEnd);
         changes.push({label, before, after, beforeStart, beforeEnd, afterStart, afterEnd, apply});
      }

      function replace(line, start, end, text) {
         const pieces = [];
         for (const point of line.points.slice(start, end).flat()) {
            const previous = pieces[pieces.length - 1];
            if (previous && previous.node === point.node && previous.end >= point.start)
               previous.end = Math.max(previous.end, point.end);
            else
               pieces.push({...point});
         }
         if (!pieces.length) {
            const point = start ? line.points[start - 1].at(-1) : line.points[0][0];
            const offset = start ? point.end : point.start;
            pieces.push({node: point.node, start: offset, end: offset});
         }
         // Change text only: a range deletion could also remove tags or photos.
         const parts = Array.from(text);
         const replacements = pieces.map((part, i) =>
            parts.splice(0, i === pieces.length - 1 ? parts.length : part.end - part.start).join(''));
         for (let i = pieces.length - 1; i >= 0; i--) {
            const {node, start: from, end: to} = pieces[i];
            if (rich)
               node.replaceData(from, to - from, replacements[i]);
            else
               source.setRangeText(escapeText(replacements[i]), from, to);
         }
         notify();
      }

      function insert(beforeLine, texts) {
         const point = beforeLine?.points[0][0];
         const leading = !point && (lines.length || (rich ? rich.querySelector('[data-recipe-photo]') : source.value.trim()));
         if (rich) {
            // Store the end offset now so repeated appends apply in reverse order.
            const end = rich.childNodes.length;
            return () => {
               const fragment = doc.createDocumentFragment();
               if (leading) fragment.append(doc.createElement('br'));
               texts.forEach((text, i) => {
                  if (i) fragment.append(doc.createElement('br'));
                  fragment.append(text);
               });
               if (point) fragment.append(doc.createElement('br'));
               const range = doc.createRange();
               range.setStart(point ? point.node : rich, point ? point.start : end);
               range.insertNode(fragment);
               notify();
            };
         }
         const end = point ? point.start : source.value.length;
         const divider = markup ? '<br>' : '\n';
         const text = (leading ? divider : '') + texts.map(escapeText).join(divider) + (point ? divider : '');
         return () => {
            source.setRangeText(text, end, end);
            notify();
         };
      }

      if (!lines.length) {
         if (!imported.length) return [];
         const text = imported.join('\n');
         addChange('Add instructions', '', 0, 0, text, 0, text.length, insert(null, imported));
         return changes;
      }

      function updateLine(line, i, after) {
         const range = ingredientRange(line) || garbledAmount(line);
         const edits = [];
         if (range) {
            const afterText = line.text.slice(0, range.start) + range.replacement + line.text.slice(range.end);
            edits.push({label: range.label || 'Ingredient range', start: range.start, end: range.end,
               afterText, nextStart: range.start, nextEnd: range.start + range.replacement.length,
               replaceStart: range.start, replaceEnd: range.end, replacement: range.replacement});
         }
         if (after !== undefined) {
            textEdits(line.text, after, (start, end, nextStart, nextEnd) => {
               if (range && (start < range.end && end > range.start ||
                   start === end && start >= range.start && start <= range.end)) return;
               const beforePart = line.text.slice(start, end);
               const afterPart = after.slice(nextStart, nextEnd);
               if (beforePart === afterPart) return;
               const [first, last] = sameEdges(beforePart, afterPart);
               const step = after.match(/^\s*(\d+)[.,:)]?\s+/)?.[1];
               edits.push({label: step ? `Step ${step}` : `Instruction ${i + 1}`, start, end,
                  afterText: after, nextStart, nextEnd, replaceStart: start + first, replaceEnd: end - last,
                  replacement: afterPart.slice(first, afterPart.length - last)});
            });
         }
         edits.sort((a, b) => a.start - b.start);
         for (const edit of edits) {
            addChange(edit.label, line.text, edit.start, edit.end, edit.afterText, edit.nextStart, edit.nextEnd,
               () => replace(line, edit.replaceStart, edit.replaceEnd, edit.replacement));
         }
      }

      const pairs = align(lines.map(line => lineInfo(line.text)), imported.map(lineInfo),
         (a, b) => lineScore(a, b, lines.length === 1 && imported.length === 1));
      let importedAt = 0;
      let savedAt = 0;
      for (const [i, j] of [...pairs, [lines.length, imported.length]]) {
         const beforeLine = lines[i < lines.length ? i : pairs.length ? savedAt : lines.length];
         if (i < lines.length) while (savedAt < i) updateLine(lines[savedAt], savedAt++);
         while (importedAt < j) {
            const text = imported[importedAt++];
            addChange('Add step', '', 0, 0, text, 0, text.length, insert(beforeLine, [text]));
         }
         if (i === lines.length) while (savedAt < i) updateLine(lines[savedAt], savedAt++);
         if (i < lines.length) updateLine(lines[i], i, imported[j]);
         savedAt = i + 1;
         importedAt = j + 1;
      }
      return changes;
   }

   Object.assign(window, {recipeTextChanges});
}());
