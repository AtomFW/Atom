/**
 * Texts of the application in JavaScript, the same as t() in PHP.
 *
 *     // Texts put in the page by PHP: 'texts' => $app->translator->forScript(['cart'])
 *     const lang = new AtomTranslate({{js:texts}});
 *
 *     // Or read from the server; the groups must be listed in TRANSLATION_SCRIPT_GROUPS
 *     const lang = await AtomTranslate.load('pl', ['cart']);
 *
 *     lang.t('cart.title');
 *     lang.t('cart.items', {count: 3});
 *     lang.money(12.5, 'PLN'); lang.date(order.created_at); lang.ago(comment.added_at);
 *
 * Texts are not escaped, so show them with textContent, not innerHTML.
 */
class AtomTranslate {
    #texts;
    #plural;
    #noted = new Set();
    #timeZone;

    /**
     * @param {{locale: string, timeZone?: string, texts: Object<string, string|Object<string, string>>}} data Result of Translator::forScript()
     */
    constructor(data) {
        if (!data || typeof data.locale !== 'string' || !data.texts || typeof data.texts !== 'object') {
            throw new TypeError('AtomTranslate needs data from Translator::forScript().');
        }
        this.locale = data.locale;
        this.#timeZone = data.timeZone;
        this.#texts = new Map(Object.entries(data.texts));
        this.#plural = new Intl.PluralRules(data.locale);
    }

    /**
     * @param {string} locale
     * @param {string[]} [groups] Without it all public groups are read
     * @param {string} [address] Start of the address, when the application is not in the main directory of the domain
     * @returns {Promise<AtomTranslate>}
     */
    static async load(locale, groups = [], address = '/_atom/lang/') {
        const query = groups.length > 0 ? '?groups=' + groups.map(encodeURIComponent).join(',') : '';
        const response = await fetch(address + encodeURIComponent(locale) + query, {headers: {Accept: 'application/json'}});
        if (!response.ok) {
            throw new Error(`Texts for the language "${locale}" cannot be read (status ${response.status}).`);
        }

        return new AtomTranslate(await response.json());
    }

    /**
     * @param {string} key For example cart.title
     * @param {Object<string, string|number>} [values] Values for the names in braces; count also chooses the form
     * @returns {string} The key itself when there is no such text
     */
    t(key, values = {}) {
        let text = this.#texts.get(key);
        if (text === undefined) {
            this.#note(`There is no text "${key}" in the language "${this.locale}".`);

            return key;
        }

        if (typeof text !== 'string') {
            const count = Object.hasOwn(values, 'count') ? values.count : undefined;
            if (typeof count === 'number' && Number.isFinite(count)) {
                text = text['=' + count] ?? text[this.#plural.select(Math.abs(count))] ?? text.other;
            } else {
                this.#note(`The text "${key}" needs a number "count".`);
                text = text.other;
            }
        }

        return text.replace(/\{([A-Za-z_]\w*)\}/g, (found, name) => {
            if (Object.hasOwn(values, name) && values[name] !== null && values[name] !== undefined) {
                return String(values[name]);
            }
            this.#note(`The text "${key}" got no value for ${found}.`);

            return found;
        });
    }

    /**
     * @param {string} key
     * @returns {boolean}
     */
    has(key) {
        return this.#texts.has(key);
    }

    /**
     * @param {number|string} value
     * @param {Intl.NumberFormatOptions} [options]
     * @returns {string} 1234,5 in Polish, 1,234.5 in English
     */
    number(value, options = {}) {
        return new Intl.NumberFormat(this.locale, options).format(AtomTranslate.#number(value));
    }

    /**
     * @param {number|string} amount In whole units, not in cents
     * @param {string} currency Three letters, such as PLN
     * @returns {string}
     */
    money(amount, currency) {
        return this.number(amount, {style: 'currency', currency});
    }

    /**
     * @param {number} share 0.25 means 25%
     * @param {number} [decimals]
     * @returns {string}
     */
    percent(share, decimals = 0) {
        return this.number(share, {style: 'percent', minimumFractionDigits: decimals, maximumFractionDigits: decimals});
    }

    /**
     * Shown in the time zone of the application, the same as by PHP.
     *
     * @param {Date|number|string} date A number is Unix time in seconds, as in PHP. A text with a time is in UTC, as in the
     *     database; a text with a date only stays on the same day
     * @param {Intl.DateTimeFormatOptions} [options]
     * @returns {string}
     */
    date(date, options = {dateStyle: 'medium'}) {
        const timeZone = AtomTranslate.#DAY.test(date) ? 'UTC' : this.#timeZone;

        return new Intl.DateTimeFormat(this.locale, {timeZone, ...options}).format(AtomTranslate.#date(date));
    }

    /**
     * How long ago, or in how much time: "3 godziny temu", "za 2 dni".
     *
     * @param {Date|number|string} date
     * @param {number} [now] Milliseconds
     * @returns {string}
     */
    ago(date, now = Date.now()) {
        const seconds = Math.trunc((AtomTranslate.#date(date).getTime() - now) / 1000);
        const [unit, size] = [['year', 31536000], ['month', 2592000], ['day', 86400], ['hour', 3600], ['minute', 60]]
            .find(([, length]) => Math.abs(seconds) >= length) ?? ['now', 1];

        return unit === 'now'
            ? new Intl.RelativeTimeFormat(this.locale, {numeric: 'auto'}).format(0, 'second')
            : new Intl.RelativeTimeFormat(this.locale).format(Math.trunc(seconds / size), unit);
    }

    static #DAY = /^\d{4}-\d{2}-\d{2}$/;

    static #number(value) {
        const number = typeof value === 'string' && value.trim() !== '' ? Number(value) : value;
        if (typeof number !== 'number' || !Number.isFinite(number)) {
            throw new TypeError(`"${value}" is not a number.`);
        }

        return number;
    }

    static #date(value) {
        let date = value;
        if (typeof value === 'number') {
            date = new Date(value * 1000);
        } else if (typeof value === 'string' && /^\d{4}-\d{2}-\d{2}/.test(value)) {
            // Without a zone the browser would take its own one, while the database keeps UTC.
            const iso = value.replace(' ', 'T');
            date = new Date(iso.includes('T') && !/(Z|[+-]\d{2}:?\d{2})$/i.test(iso) ? iso + 'Z' : iso);
        }
        if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
            throw new TypeError(`"${value}" is not a date.`);
        }

        return date;
    }

    #note(problem) {
        if (!this.#noted.has(problem)) {
            this.#noted.add(problem);
            console.warn(problem);
        }
    }
}

globalThis.AtomTranslate = AtomTranslate;
