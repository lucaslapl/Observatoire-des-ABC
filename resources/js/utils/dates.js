/**
 * Lecture et formatage des dates reçues en props Inertia, sans décalage
 * de fuseau horaire.
 *
 * Piège : `new Date('2026-07-09')` (jour seul) est interprété comme minuit
 * UTC — à la Guadeloupe ou à La Réunion, le formatage local affiche alors
 * la veille. Les dates « jour seul » sont donc ancrées à MIDI local (même
 * pattern que Pages/Map.vue) : construites et formatées dans le même
 * fuseau, le jour calendaire est toujours préservé, quel que soit le
 * fuseau du navigateur ou du serveur SSR.
 *
 * Les date-heures « YYYY-MM-DD HH:MM:SS » (format LocalTime::heure) sont,
 * elles, lues en heure locale : remplacer l'espace par « T » donne un
 * parsing local garanti par la spec ECMAScript.
 */

/**
 * @param {string|null|undefined} d date « YYYY-MM-DD » ou date-heure « YYYY-MM-DD HH:MM:SS »
 * @returns {Date|null} null si l'entrée est vide ou invalide
 */
export function parseDateProp(d) {
    if (!d) {
        return null;
    }
    const s = String(d).trim();
    if (s === '') {
        return null;
    }
    const dt = s.length <= 10
        ? new Date(`${s.slice(0, 10)}T12:00:00`)
        : new Date(s.includes('T') ? s : s.replace(' ', 'T'));

    return Number.isNaN(dt.getTime()) ? null : dt;
}

/**
 * Formate une date de prop en français. Par défaut : « 9 juillet 2026 ».
 *
 * @param {string|null|undefined} d
 * @param {Intl.DateTimeFormatOptions} [options]
 * @returns {string} chaîne vide si la date est absente ou invalide
 */
export function formatDateProp(d, options = { day: 'numeric', month: 'long', year: 'numeric' }) {
    const dt = parseDateProp(d);

    return dt ? dt.toLocaleDateString('fr-FR', options) : '';
}
