(function () {
   const CHUNK_BYTES = 1024 * 1024;
   const LABELS = {
      uploading: 'Uploading',
      queued: 'Waiting to run',
      running: 'Running',
      failed: 'Failed',
      done: 'Done',
   };

   const form = document.getElementById('pdf-upload-form');

   // Upload panel: chunked, ordered, resumable transfer of one PDF.
   if (form) {
      const input = document.getElementById('pdf-file');
      const statusEl = document.getElementById('pdf-upload-status');
      const progressWrap = document.getElementById('pdf-upload-progress');
      const bar = document.getElementById('pdf-upload-bar');
      const text = document.getElementById('pdf-upload-text');
      const startButton = document.getElementById('pdf-upload-start');
      const resumeButton = document.getElementById('pdf-upload-resume');
      let file = null;
      let job = null;
      let offset = 0;
      let working = false;

      const megabytes = bytes => (bytes / (1024 * 1024)).toFixed(1) + ' MB';

      const show = message => { statusEl.textContent = message; };

      function progress(at) {
         progressWrap.hidden = false;
         const whole = file.size ? Math.min(100, Math.round(at / file.size * 100)) : 0;
         bar.style.width = whole + '%';
         text.textContent = megabytes(Math.min(at, file.size)) + ' of ' + megabytes(file.size) + ' uploaded.';
      }

      async function payload(response) {
         const data = await response.json().catch(() => null);
         if (!response.ok || !data || typeof data !== 'object')
            throw new Error(data && data.error ? data.error : 'The import service is unavailable. Try again.');
         return data;
      }

      async function post(action, fields) {
         const data = new FormData();
         data.set('action', action);
         data.set('recipe_token', form.querySelector('input[name="recipe_token"]').value);
         for (const [key, value] of Object.entries(fields || {})) data.set(key, value);
         const response = await fetch('pdf-import.php', { method: 'POST', body: data });
         return payload(response);
      }

      async function state() {
         const response = await fetch('pdf-import.php?job=' + encodeURIComponent(job) + '&json=1');
         return payload(response);
      }

      async function send() {
         while (offset < file.size) {
            const end = Math.min(offset + CHUNK_BYTES, file.size);
            try {
               const sent = await post('chunk', { job, offset: String(offset), chunk: file.slice(offset, end) });
               if (typeof sent.size !== 'number' || sent.size <= offset)
                  throw new Error('A part of the PDF was not confirmed. Resuming.');
               offset = Math.min(sent.size, file.size);
            } catch (error) {
               // A dropped connection is common on phones: reconnect to the
               // server's copy and continue from the last confirmed byte.
               const check = await state();
               if (Number(check.bytes) === offset) throw error;
               if (check.status === 'queued') return;
               if (check.status !== 'uploading')
                  throw new Error('This upload already finished. Open it in Recent imports.');
               offset = Math.min(Number(check.bytes) || 0, file.size);
            }
            progress(offset);
         }
      }

      async function run() {
         if (working) return;
         if (!file) {
            file = input.files && input.files[0] ? input.files[0] : null;
            if (!file) {
               show('Choose a recipe book PDF to import.');
               return;
            }
            const problems = [];
            if (!/\.pdf$/i.test(file.name))
               problems.push('The file must be a PDF (its name ends in .pdf).');
            if (file.size <= 0)
               problems.push('The file is empty.');
            if (problems.length) {
               show(problems.join(' '));
               file = null;
               return;
            }
         }
         working = true;
         startButton.disabled = true;
         input.disabled = true;
         resumeButton.hidden = true;
         show('Starting the upload…');
         try {
            if (!job) {
               const created = await post('start', { name: file.name });
               job = created.job;
               offset = 0;
            }
            const check = await state();
            if (['queued', 'running', 'done'].includes(check.status)) {
               working = false;
               show('Upload finished. Opening it.');
               window.location.href = 'pdf-import.php?job=' + encodeURIComponent(job);
               return;
            }
            if (check.status !== 'uploading')
               throw new Error('This upload already finished. Open it in Recent imports.');
            offset = Math.min(Number(check.bytes) || 0, file.size);
            progress(offset);
            await send();
            show('Finishing the upload…');
            await post('complete', { job, size: String(file.size) });
            working = false;
            show('Upload finished. Opening it.');
            window.location.href = 'pdf-import.php?job=' + encodeURIComponent(job);
            return;
         } catch (error) {
            show(error.message || 'The upload failed. Try Resume upload.');
            if (job) resumeButton.hidden = false;
         }
         working = false;
         startButton.disabled = false;
         input.disabled = false;
      }

      input.addEventListener('change', function () {
         const picked = input.files && input.files[0] ? input.files[0] : null;
         if (picked && picked !== file && job) {
            job = null;
            offset = 0;
         }
         file = picked;
         show('');
      });
      form.addEventListener('submit', function (event) {
         event.preventDefault();
         run();
      });
      resumeButton.addEventListener('click', function () {
         if (!file) {
            show('Choose the same PDF again to resume this upload.');
            return;
         }
         run();
      });
      window.addEventListener('beforeunload', function (event) {
         if (!working) return;
         event.preventDefault();
         event.returnValue = 'An upload is still running.';
      });
   }

   // Job panel: follow a running import and reload when it settles.
   const panel = document.getElementById('pdf-job');
   if (!panel) return;
   if (!['uploading', 'queued', 'running'].includes(String(panel.dataset.status || ''))) return;

   const badge = document.getElementById('pdf-status');
   const wrap = document.getElementById('pdf-progress');
   const bar = wrap ? wrap.querySelector('.pdf-progress-bar') : null;
   const label = document.getElementById('pdf-progress-text');
   const timer = setInterval(async function () {
      if (document.hidden) return;
      let check;
      try {
         const response = await fetch('pdf-import.php?job=' + encodeURIComponent(panel.dataset.job) + '&json=1');
         check = await response.json();
      } catch (error) {
         return;
      }
      if (!check || typeof check.status !== 'string') return;
      if (check.error) {
         clearInterval(timer);
         return;
      }
      if (check.status === 'done' || check.status === 'failed') {
         clearInterval(timer);
         window.location.reload();
         return;
      }
      panel.dataset.status = check.status;
      if (badge) {
         badge.textContent = LABELS[check.status] || check.status;
         badge.className = 'pdf-status pdf-status-' + check.status;
      }
      const pages = Number(check.pages) || 0;
      const processed = Number(check.processed) || 0;
      if (wrap) {
         if (pages > 0) {
            wrap.removeAttribute('data-indeterminate');
            if (bar) bar.style.width = Math.min(100, Math.round(processed / pages * 100)) + '%';
         } else {
            wrap.setAttribute('data-indeterminate', '');
         }
      }
      if (label)
         label.textContent = check.message || (pages > 0
            ? 'Processed page ' + Math.min(processed, pages) + ' of ' + pages + '.'
            : (check.status === 'running' ? 'Running.' : 'Waiting for the importer to start.'));
   }, 4000);
}());
