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

   // Printed typography is not a correction: glyph fractions, curly quotes, dashes.
   function plain(text) {
      return text.replace(/(\d)\s*(?=[¼½¾⅓⅔⅕⅖⅗⅘⅙⅚⅛⅜⅝⅞])/g, '$1 ')
         .replace(/[¼½¾⅓⅔⅕⅖⅗⅘⅙⅚⅛⅜⅝⅞]/g, glyph => asciiFractions[glyph])
         .replace(/⁄/g, '/').replace(/[‘’′]/g, "'").replace(/[“”″]/g, '"').replace(/[–—]/g, '-');
   }

   const measureWords = ('teaspoon tablespoon tsp tbs tbsp cup pound lb lbs ounce oz gram pinch dash clove slice can bunch ' +
      'large medium small inch about each to or and of a in on the into cut half thick thin diagonal page see plus ' +
      'fresh freshly ground chopped minced sliced drained rinsed grated peeled pitted seeded cored shredded divided ' +
      'trimmed beaten packed finely optional taste toasted grilled cooked uncooked whole').split(' ');
   const textWords = text => (text.toLowerCase().match(/\p{L}{2,}/gu) || []);

   // Scans misread a letter or drop a space: "qarlic", "uinegar", "choppedfresh".
   function similar(a, b) {
      if (a === b || a === b + 's' || b === a + 's' || a === b + 'es' || b === a + 'es') return true;
      if (Math.min(a.length, b.length) < 4 || Math.abs(a.length - b.length) > 1) return false;
      let i = 0;
      while (i < a.length && a[i] === b[i]) i++;
      return [[1, 1], [1, 0], [0, 1]].some(([x, y]) => a.slice(i + x) === b.slice(i + y));
   }

   // Index runs of saved lines before the first numbered step (or left over at the
   // very end) that only repeat the imported ingredient list.
   function ingredientBlocks(lines, ingredients) {
      const first = lines.findIndex(line => numbered.test(line.text));
      const named = ingredients.filter(item => typeof item?.name === 'string' && textWords(item.name).length);
      if (first < 0 || !named.length) return [];
      const vocabulary = [...new Set([...measureWords, ...named.flatMap(item =>
         textWords(`${item.name} ${item.comment || ''} ${item.preparation || ''}`))])];
      const known = word => vocabulary.some(other => similar(word, other)) ||
         vocabulary.some(other => other.length > 2 && word.startsWith(other) && vocabulary.includes(word.slice(other.length)));
      const names = [...new Set(named.flatMap(item => textWords(item.name)))].filter(word => !measureWords.includes(word));
      const start = /^[^\p{L}\p{N}]*(?:\p{N}|[lIY]\s?\/|about\b|pinch\b|dash\b|a pinch\b)/u;
      function kind(line, follows) {
         const text = line.text.replace(/\(page \d+\)/gi, '');
         const words = textWords(text);
         // Steps, notes and sentences (such as an introduction) always stay.
         if (numbered.test(text) || note.test(text) || /^cook.?s note/i.test(text) ||
             words.length > 5 && /^\p{Lu}.*[.!?]$/u.test(text)) return false;
         const covered = words.filter(known).length / (words.length || 1);
         if (start.test(text) && covered >= 0.7 && words.some(word => names.some(name => similar(word, name)) ||
             known(word) && !measureWords.includes(word))) return true;
         return follows && words.length > 0 && words.length <= 8 && covered >= 0.75;
      }
      const runs = [];
      const scan = (from, to) => {
         for (let i = from, run = null; i < to; i++) {
            if (!kind(lines[i], run && run[1] === i)) continue;
            if (run && run[1] === i) run[1] = i + 1;
            else runs.push(run = [i, i + 1]);
         }
      };
      scan(0, first);
      let tail = lines.length;
      while (tail > first && kind(lines[tail - 1], true)) tail--;
      while (tail < lines.length && !start.test(lines[tail].text)) tail++;
      scan(tail, lines.length);
      const found = textWords(runs.flatMap(([a, b]) => lines.slice(a, b).map(line => line.text)).join(' '));
      const recognised = named.filter(item => {
         const words = textWords(item.name.split(',')[0]);
         return words.filter(word => found.some(other => similar(word, other) || other.includes(word))).length >= words.length * 0.6;
      });
      return recognised.length * 2 >= named.length ? runs : [];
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

      // Delete lines and their breaks, keeping photos and any other markup.
      function removeLines(from, to) {
         const first = lines[from].points[0][0];
         const next = lines[to]?.points[0][0];
         const last = next ? null : lines[from - 1]?.points.at(-1).at(-1);
         const markers = text => (text.match(photo) || []).join('');
         return () => {
            if (rich) {
               const range = doc.createRange();
               range.selectNodeContents(rich);
               range.setStart((last || first).node, last ? last.end : first.start);
               if (next) range.setEnd(next.node, next.start);
               const nodes = [];
               const walker = doc.createTreeWalker(rich);
               while (walker.nextNode()) nodes.push(walker.currentNode);
               const gone = nodes.filter(node => range.intersectsNode(node) &&
                  !node.parentElement.closest('[data-recipe-photo], [contenteditable="false"]') &&
                  (node.nodeType === 3 || node.tagName === 'BR' &&
                     range.comparePoint(node.parentNode, Array.prototype.indexOf.call(node.parentNode.childNodes, node)) === 0 &&
                     range.comparePoint(node.parentNode, Array.prototype.indexOf.call(node.parentNode.childNodes, node) + 1) === 0));
               const parents = new Set();
               for (const node of gone) {
                  for (let parent = node.parentNode; parent !== rich; parent = parent.parentNode) parents.add(parent);
                  if (node.nodeType !== 3) {
                     node.remove();
                     continue;
                  }
                  const begin = node === range.startContainer ? range.startOffset : 0;
                  const end = node === range.endContainer ? range.endOffset : node.length;
                  node.replaceData(begin, end - begin, markers(node.data.slice(begin, end)));
               }
               // Reverse page order visits children before their parents.
               Array.from(rich.querySelectorAll('*')).reverse().forEach(element => {
                  if (parents.has(element) && !element.textContent.trim() && !element.matches('[data-recipe-photo]') &&
                      !element.querySelector('br, img, [data-recipe-photo]')) element.remove();
               });
            } else {
               const begin = last ? last.end : first.start;
               const end = next ? next.start : source.value.length;
               const kept = source.value.slice(begin, end).match(
                  markup ? /<(?!br\b)[^>]*>|\[\[photo:[0-9a-f]{32}\]\]/gi : photo)?.join('') || '';
               let cleaned = kept;
               for (let before; before !== cleaned;) {
                  before = cleaned;
                  cleaned = cleaned.replace(/<([a-z][a-z0-9]*)\b[^>]*><\/\1>/gi, '');
               }
               source.setRangeText(cleaned, begin, end);
            }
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
               if (beforePart === afterPart ||
                   plain(line.text.slice(0, start) + afterPart + line.text.slice(end)) === plain(line.text)) return;
               const [first, last] = sameEdges(beforePart, afterPart);
               const step = after.match(/^\s*(\d+)[.,:)]?\s+/)?.[1];
               edits.push({label: step ? `Step ${step}` : `Instruction ${i + 1}`, start, end,
                  afterText: after, nextStart, nextEnd, replaceStart: start + first, replaceEnd: end - last,
                  replacement: afterPart.slice(first, afterPart.length - last)});
            });
         }
         edits.sort((a, b) => a.start - b.start);
         if (!edits.length) return;
         // One entry per line: show the whole line with every fix in it.
         let fixed = line.text;
         for (const edit of edits.slice().reverse())
            fixed = fixed.slice(0, edit.replaceStart) + edit.replacement + fixed.slice(edit.replaceEnd);
         const [start, end] = [edits[0].start, Math.max(...edits.map(edit => edit.end))];
         const fix = () => edits.slice().reverse().forEach(edit =>
            replace(line, edit.replaceStart, edit.replaceEnd, edit.replacement));
         if (edits.length === 1) {
            const edit = edits[0];
            addChange(edit.label, line.text, start, end, edit.afterText, edit.nextStart, edit.nextEnd, fix);
         } else {
            changes.push({label: edits.at(-1).label, before: line.text, after: fixed, beforeStart: start, beforeEnd: end,
               afterStart: start, afterEnd: end + fixed.length - line.text.length, apply: fix});
         }
      }

      const blocks = ingredientBlocks(lines, ingredientLines);
      const listed = new Set(blocks.flatMap(([from, to]) => Array.from({length: to - from}, (_, i) => from + i)));
      // A lowercase line after an unfinished one is the same sentence, wrapped.
      const kept = [];
      lines.forEach((line, i) => {
         if (listed.has(i)) return;
         const previous = kept.at(-1);
         if (previous?.end === i && /^\p{Ll}/u.test(line.text) && !/[.!?:]$/.test(previous.text)) {
            previous.text += ' ' + line.text;
            previous.points = [...previous.points, [], ...line.points];
            previous.end = i + 1;
         } else {
            kept.push({text: line.text, points: line.points, at: i, end: i + 1});
         }
      });
      // Changes stay in page order: they are applied from the last to the first.
      function dropBlocks(before) {
         while (blocks.length && blocks[0][0] < before) {
            const [from, to] = blocks.shift();
            const text = lines.slice(from, to).map(line => line.text).join('\n');
            changes.push({label: 'Remove ingredient list from the instructions', before: text, after: '',
               beforeStart: 0, beforeEnd: text.length, afterStart: 0, afterEnd: 0, apply: removeLines(from, to)});
         }
      }
      function updateKept(k, after) {
         dropBlocks(kept[k].at);
         updateLine(kept[k], kept[k].at, after);
      }

      const pairs = align(kept.map(line => lineInfo(line.text)), imported.map(lineInfo),
         (a, b) => lineScore(a, b, kept.length === 1 && imported.length === 1));
      let importedAt = 0;
      let savedAt = 0;
      for (const [i, j] of [...pairs, [kept.length, imported.length]]) {
         const beforeLine = kept[i < kept.length ? i : pairs.length ? savedAt : kept.length];
         if (i < kept.length) while (savedAt < i) updateKept(savedAt++);
         while (importedAt < j) {
            const text = imported[importedAt++];
            dropBlocks(beforeLine ? beforeLine.at : lines.length);
            addChange('Add step', '', 0, 0, text, 0, text.length, insert(beforeLine, [text]));
         }
         if (i === kept.length) while (savedAt < i) updateKept(savedAt++);
         if (i < kept.length) updateKept(i, imported[j]);
         savedAt = i + 1;
         importedAt = j + 1;
      }
      dropBlocks(lines.length);
      return changes;
   }

   Object.assign(window, {recipeTextChanges});
}());
