// A text brought to the forms the site searches by, for the lists a page narrows as the reader types: the Arabic
// «ي» and «ك» to the Persian «ی» and «ک», the hamza seats to «ا», «و» and «ی», «ة» and «ۀ» to «ه», the vowel
// marks, the tatweel and the hamza left out, a ZWNJ a space, Persian and Arabic digits Latin ones, lower case.
// The forms of app/Helpers/TextNormalizer.php and app/Support/TextSearch.php: keep the three in step.
export const normalize = (text) => String(text ?? '')
    .replace(/[أإآٱٰﺍﺎ]/g, 'ا')
    .replace(/[يىئ]/g, 'ی')
    .replace(/ك/g, 'ک')
    .replace(/ؤ/g, 'و')
    .replace(/[ةۃہۂھۀ]/g, 'ه')
    .replace(/[ً-ٟءـۥۦ‍؜​‎‏‪-‮⁦-⁩﻿]/g, '')
    .replace(/[۰-۹]/g, (d) => String(d.charCodeAt(0) - 0x06F0))
    .replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660))
    .replace(/[\s‌]+/g, ' ')
    .trim()
    .toLowerCase();

// whether `text` holds what was typed, both brought to those forms
export const matches = (text, typed) => normalize(text).includes(normalize(typed));
