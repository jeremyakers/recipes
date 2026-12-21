(function () {
   const accents = /[\u0300-\u036f]/g;
   const punctuation = /[^\p{L}\p{N}%]+/gu;

   // Recipes vary between plural and singular names for the same food. Strip
   // only the standard plural endings and nothing else: removing more could
   // merge different foods, brands or qualifiers.
   function singular(word) {
      if (word.endsWith('ies')) return word.slice(0, -3) + 'y';
      if (/(?:ch|sh|ss|x)es$/.test(word) || word.endsWith('oes')) return word.slice(0, -2);
      if (word.length >= 4 && word.endsWith('s') && !/(?:ss|us|is)$/.test(word))
         return word.slice(0, -1);
      return word;
   }

   function recipeIngredientKey(name) {
      if (typeof name !== 'string') return '';
      // Recipes name a qualified food either way: "Flour, whole wheat" and
      // "whole wheat flour". Rotate the part after the comma to the front
      // instead of sorting, so normal word order survives for everything else.
      const text = name.replace(/&/g, ' and ')
         .normalize('NFKD').replace(accents, '').toLowerCase()
         .replace(/\blow[\s-]+fat\b/g, 'lowfat');
      const segments = text.split(',');
      const rotated = segments.length > 1 ?
         segments.slice(1).join(' ').trim() + ' ' + segments[0].trim() : text;
      const words = rotated.replace(punctuation, ' ').trim().split(/\s+/).filter(Boolean);
      const tokens = words.map(singular);
      const key = tokens.join(' ');
      // Keep explicit preparation qualifiers. Only the legacy frozen strawberry
      // wording treats slicing as a recipe note, unless it has its own qualifier.
      if (tokens.includes('sliced')
          && !segments.slice(1).some(part => part.replace(punctuation, ' ').trim() === 'sliced')) {
         const unsliced = tokens.filter(word => word !== 'sliced').join(' ');
         if (/^(?:frozen(?: (?:un)?sweetened)?|(?:un)?sweetened frozen) strawberry$/.test(unsliced))
            return unsliced;
      }
      // A whole egg is distinct from whites, yolks and egg substitutes.
      if (key === 'whole egg') return 'egg';
      if (key === 'white egg' && segments.length === 2) return 'egg white';
      return key;
   }

   function slicedNote(imported, existing, comment) {
      if (!/\bsliced\b/i.test(imported) || !/\bfrozen\b/i.test(imported)
          || /\bsliced\b/i.test(existing) || /\bsliced\b/i.test(comment)) return comment;
      return [comment, 'sliced'].filter(Boolean).join(' — ');
   }

   Object.assign(window, {recipeIngredientKey, slicedNote});
}());
