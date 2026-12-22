(function () {
   const panel = document.getElementById('recipe-photos');
   const form = document.getElementById('recipe-editor-form');
   const editor = document.getElementById('instructions-editor');
   const source = document.getElementById('instructions');
   if (!panel || !form || !editor || !source) return;

   const list = document.getElementById('recipe-photo-list');
   const picker = document.getElementById('recipe-photo-files');
   const template = document.getElementById('recipe-photo-template');
   const status = document.getElementById('recipe-photo-status');
   const rows = new Map(Array.from(list.children, row => [row.dataset.photoId, row]));
   const files = new Map();
   const imported = new Map();
   const maxBytes = Number(panel.dataset.photoLimit);
   const maxTotal = Number(panel.dataset.photoTotal);
   const marker = id => `[[photo:${id}]]`;
   const markers = /\[\[photo:([0-9a-f]{32})\]\]/g;
   const initialHtml = editor.innerHTML;
   const initialSource = source.value;
   let caret;
   let preparing = false;

   function preview(id) {
      const row = rows.get(id);
      const thumbnail = row?.querySelector('img[src]');
      if (!thumbnail) return null;
      const span = document.createElement('span');
      const image = thumbnail.cloneNode();
      span.className = 'recipe-photo-preview';
      span.contentEditable = 'false';
      span.dataset.recipePhoto = id;
      image.alt = row.querySelector('[data-photo-caption]').value || 'Recipe photo';
      span.append(image);
      return span;
   }

   // Replace just known markers in text nodes, not HTML or attribute values.
   const walker = document.createTreeWalker(editor, NodeFilter.SHOW_TEXT);
   const textNodes = [];
   while (walker.nextNode()) textNodes.push(walker.currentNode);
   for (const node of textNodes) {
      let from = 0;
      const fragment = document.createDocumentFragment();
      for (const match of node.data.matchAll(markers)) {
         const photo = preview(match[1]);
         if (!photo) continue;
         fragment.append(node.data.slice(from, match.index), photo);
         from = match.index + match[0].length;
      }
      if (from) {
         fragment.append(node.data.slice(from));
         node.replaceWith(fragment);
      }
   }

   document.addEventListener('selectionchange', function () {
      const selection = window.getSelection();
      if (selection?.rangeCount && editor.contains(selection.getRangeAt(0).commonAncestorContainer))
         caret = selection.getRangeAt(0).cloneRange();
   });

   function insert(id) {
      if (editor.hidden) {
         source.setRangeText(marker(id), source.selectionEnd, source.selectionEnd, 'end');
         source.focus();
         source.dispatchEvent(new Event('input', {bubbles: true}));
         return;
      }
      const photo = preview(id);
      if (!photo) return;
      editor.focus();
      const range = caret && editor.contains(caret.commonAncestorContainer) ? caret : document.createRange();
      if (range !== caret) {
         range.selectNodeContents(editor);
         range.collapse(false);
      }
      range.collapse(false);
      const space = document.createTextNode('\u00a0');
      const fragment = document.createDocumentFragment();
      fragment.append(photo, space);
      range.insertNode(fragment);
      range.setStartAfter(space);
      range.collapse(true);
      const selection = window.getSelection();
      selection.removeAllRanges();
      selection.addRange(range);
      caret = range.cloneRange();
      editor.dispatchEvent(new Event('input', {bubbles: true}));
   }

   function updateRow(row) {
      const id = row.dataset.photoId;
      const removed = row.querySelector('[data-photo-remove]').checked;
      const button = row.querySelector('[data-photo-insert]');
      button.hidden = !row.querySelector('img[src]');
      button.disabled = removed;
      editor.querySelectorAll(`[data-recipe-photo="${id}"] img`).forEach(img => {
         img.alt = row.querySelector('[data-photo-caption]').value || 'Recipe photo';
         img.parentElement.classList.toggle('recipe-photo-removed', removed);
      });
   }

   const sourcePhotos = document.getElementById('estimate-photos');
   const imports = document.getElementById('recipe-import-attachments');
   function openPhoto(image, label) {
      const link = document.createElement('a');
      link.href = image.src;
      link.target = '_blank';
      link.rel = 'noopener';
      link.setAttribute('aria-label', `Open ${label} full-size in a new tab`);
      return link;
   }

   function refreshPhotos() {
      const gallery = sourcePhotos.querySelector('.actions');
      const seen = new Set();
      gallery.replaceChildren();
      const add = (image, key, label) => {
         if (!image || seen.has(key)) return;
         seen.add(key);
         const link = openPhoto(image, label);
         const thumbnail = image.cloneNode();
         thumbnail.className = 'recipe-photo-thumbnail';
         link.append(thumbnail);
         gallery.append(link);
      };
      for (const row of rows.values()) {
         const image = row.querySelector('img[src]');
         if (!image) continue;
         const label = row.querySelector('[data-photo-caption]').value || `photo ${gallery.childElementCount + 1}`;
         if (!image.closest('a')) {
            const link = openPhoto(image, label);
            image.replaceWith(link);
            link.append(image);
         }
         if (!row.querySelector('[data-photo-remove]').checked)
            add(image, row.dataset.photoDigest || image.src, label);
      }
      for (const image of imports?.querySelectorAll('img') || []) {
         if (!image.dataset.attached)
            add(image, image.dataset.photoDigest || image.src, image.alt);
      }
      sourcePhotos.hidden = !gallery.childElementCount;
   }
   rows.forEach(updateRow);
   refreshPhotos();
   if (imports) new MutationObserver(refreshPhotos).observe(imports, {childList: true});
   list.addEventListener('click', function (event) {
      const button = event.target.closest('[data-photo-insert]');
      if (button) insert(button.closest('[data-photo-id]').dataset.photoId);
   });
   list.addEventListener('input', function (event) {
      if (event.target.matches('[data-photo-caption], [data-photo-remove]')) updateRow(event.target.closest('[data-photo-id]'));
      if (event.target.matches('[data-photo-remove]')) refreshPhotos();
   });

   const removing = id => rows.get(id)?.querySelector('[data-photo-remove]').checked;
   const photoBytes = () => Array.from(rows, ([id, row]) => removing(id) ? 0 : Number(row.dataset.photoBytes))
      .reduce((sum, bytes) => sum + bytes, 0);

   function attach(file, original = null) {
      if (original && imported.has(original)) return;
      if (!(file instanceof Blob) || !file.size || file.size > maxBytes ||
          (file.type && !picker.accept.split(',').includes(file.type)))
         throw new Error('Choose a JPEG, PNG, WebP, or GIF photo no larger than 2 MB.');
      if (photoBytes() + file.size > maxTotal)
         throw new Error('New photos can total up to 6 MB per save. Save these photos before adding more.');
      const id = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
      const row = template.content.firstElementChild.cloneNode(true);
      row.dataset.photoId = id;
      row.dataset.photoBytes = file.size;
      row.querySelectorAll('[name]').forEach(field => { field.name = field.name.replace('__id__', id); });
      const image = row.querySelector('img');
      image.src = URL.createObjectURL(file);
      image.hidden = false;
      files.set(id, file);
      rows.set(id, row);
      if (original) imported.set(original, id);
      list.append(row);
      updateRow(row);
      refreshPhotos();
   }

   async function resizePhoto(file) {
      // Phone photos are often larger than the upload limit; keep small originals unchanged.
      if (file.size <= maxBytes || !['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) return file;
      const photo = new Image();
      const url = URL.createObjectURL(file);
      try {
         photo.src = url;
         await photo.decode();
         const canvas = document.createElement('canvas');
         const context = canvas.getContext('2d');
         let scale = Math.min(1, 1800 / Math.max(photo.naturalWidth, photo.naturalHeight));
         for (let tries = 0; tries < 4; tries++, scale *= 0.75) {
            canvas.width = Math.max(1, Math.round(photo.naturalWidth * scale));
            canvas.height = Math.max(1, Math.round(photo.naturalHeight * scale));
            context.fillStyle = '#fff';
            context.fillRect(0, 0, canvas.width, canvas.height);
            context.drawImage(photo, 0, 0, canvas.width, canvas.height);
            const jpeg = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.85));
            if (jpeg?.size && jpeg.type === 'image/jpeg' && jpeg.size <= maxBytes) return jpeg;
         }
         throw new Error();
      } finally {
         URL.revokeObjectURL(url);
      }
   }

   picker.addEventListener('change', async function () {
      const picked = Array.from(picker.files);
      picker.value = '';
      if (!picked.length) return;
      picker.disabled = preparing = true;
      status.textContent = 'Preparing photos…';
      let added = 0;
      const errors = new Set();
      for (const file of picked) {
         try {
            let photo;
            try {
               photo = await resizePhoto(file);
            } catch {
               throw new Error('Could not read or resize a photo. Try a smaller JPEG or PNG.');
            }
            attach(photo);
            added++;
         } catch (error) {
            errors.add(error.message);
         }
      }
      picker.disabled = preparing = false;
      status.textContent = [added ? `${added} photo${added === 1 ? '' : 's'} ready to save.` : '', ...errors].filter(Boolean).join(' ');
   });
   document.addEventListener('recipe-import-image', function (event) {
      const file = event.detail?.file;
      if (!file) return;
      try {
         attach(file, file);
         event.detail.preview.dataset.attached = '1';
         refreshPhotos();
         status.textContent = 'Import image added to Photos. It will be saved as home only unless you check Public.';
      } catch (error) {
         status.textContent = error.message;
      }
   });
   document.addEventListener('recipe-import-remove', function (event) {
      const file = event.detail?.file;
      const id = imported.get(file);
      if (!id) return;
      const row = rows.get(id);
      editor.querySelectorAll(`[data-recipe-photo="${id}"]`).forEach(node => node.remove());
      source.value = source.value.split(marker(id)).join('');
      URL.revokeObjectURL(row.querySelector('img').src);
      row.remove();
      rows.delete(id);
      files.delete(id);
      imported.delete(file);
      refreshPhotos();
      status.textContent = 'Import image removed from Photos.';
   });

   form.addEventListener('submit', function (event) {
      if (preparing) {
         event.preventDefault();
         status.textContent = 'Wait until the photos are ready, then save again.';
      } else if (photoBytes() > maxTotal) {
         event.preventDefault();
         status.textContent = 'New photos can total up to 6 MB per save. Mark some for removal and save again.';
      }
   });
   form.addEventListener('formdata', function (event) {
      let instructions = source.value;
      if (!editor.hidden) {
         const copy = editor.cloneNode(true);
         copy.querySelectorAll('[data-recipe-photo]').forEach(node => {
            const id = node.dataset.recipePhoto;
            node.replaceWith(marker(id));
         });
         instructions = copy.innerHTML === initialHtml ? initialSource : copy.innerHTML;
      }
      instructions = instructions.replace(markers, (token, id) => removing(id) ? '' : token);
      event.formData.set('instructions', instructions);
      files.forEach((file, id) => {
         if (!removing(id)) event.formData.append(`recipe_photo_files[${id}]`, file, file.name || 'recipe-photo');
      });
   });
   document.getElementById('recipe-photo-picker').hidden = false;
}());
