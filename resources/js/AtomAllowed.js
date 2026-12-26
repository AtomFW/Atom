/**
 * Lists from the table allowed_values in JavaScript, the same as allowed() in PHP.
 *
 *     // Lists put in the page by PHP: 'lists' => $app->allowedValues->forScript(['orders.status_id'])
 *     const allowed = new AtomAllowed({{js:lists}});
 *
 *     // Or read from the server; the lists must be named in DB_ALLOWED_VALUES_SCRIPT_LISTS
 *     const allowed = await AtomAllowed.load(['orders.status_id']);
 *
 *     const status = allowed.list('orders.status_id');
 *     status.id('sent'); status.is(order.status_id, 'sent', 'delivered'); status.label(order.status_id);
 *     status.fill(document.querySelector('#status'), order.status_id);
 *
 * A misspelt name throws an error with the correct ones. The browser can be changed by its user, so the server must check
 * every value again; models of Atom do it by themselves.
 */
class AtomAllowed {
    #lists;

    /**
     * @param {Object<string, Array<{id: number, key: string, label: string}>>} data Result of AllowedValues::forScript()
     */
    constructor(data) {
        if (!data || typeof data !== 'object' || Array.isArray(data)) {
            throw new TypeError('AtomAllowed needs data from AllowedValues::forScript().');
        }
        this.#lists = new Map(Object.entries(data).map(([name, values]) => [name, new AtomAllowedList(name, values)]));
    }

    /**
     * @param {string[]} [lists] Without it all public lists are read
     * @param {string} [address] Another address, when the application is not in the main directory of the domain
     * @returns {Promise<AtomAllowed>}
     */
    static async load(lists = [], address = '/_atom/allowed') {
        const query = lists.length > 0 ? '?lists=' + lists.map(encodeURIComponent).join(',') : '';
        const response = await fetch(address + query, {headers: {Accept: 'application/json'}});
        if (!response.ok) {
            throw new Error(`Lists of allowed values cannot be read (status ${response.status}). Are they named in DB_ALLOWED_VALUES_SCRIPT_LISTS?`);
        }

        return new AtomAllowed(await response.json());
    }

    /**
     * @param {string} name Table and column, such as orders.status_id
     * @returns {AtomAllowedList}
     */
    list(name) {
        const list = this.#lists.get(name);
        if (list === undefined) {
            throw new RangeError(`There is no list "${name}". Lists: ${[...this.#lists.keys()].join(', ')}.`);
        }

        return list;
    }

    /**
     * @returns {string[]}
     */
    names() {
        return [...this.#lists.keys()];
    }
}

/**
 * Values that can be chosen in one column. A value that was switched off is not on the list.
 */
class AtomAllowedList {
    #values;

    /**
     * @param {string} name
     * @param {Array<{id: number, key: string, label: string}>} values
     */
    constructor(name, values) {
        this.name = name;
        this.#values = values;
    }

    /**
     * @param {string} key
     * @returns {number}
     */
    id(key) {
        return this.#byKey(key).id;
    }

    /**
     * @param {number|string} id
     * @returns {string}
     */
    key(id) {
        return this.#get(id).key;
    }

    /**
     * Tells whether the value is one of the given names.
     *
     * @param {number|string|null|undefined} value
     * @param {...string} keys
     * @returns {boolean}
     */
    is(value, ...keys) {
        const wanted = keys.map((key) => this.#byKey(key));

        return wanted.includes(this.find(value));
    }

    /**
     * Name for people. Not escaped, so show it with textContent, not innerHTML.
     *
     * @param {number|string} value
     * @returns {string}
     */
    label(value) {
        return this.#get(value).label;
    }

    /**
     * @param {number|string|null|undefined} value Number or name
     * @returns {{id: number, key: string, label: string}|undefined}
     */
    find(value) {
        return this.#values.find((one) => String(one.id) === String(value)) ?? this.#values.find((one) => one.key === value);
    }

    /**
     * @returns {Array<{id: number, key: string, label: string}>} Copy of the values in the order for people
     */
    all() {
        return this.#values.map((one) => ({...one}));
    }

    /**
     * Adds the values to a select field. Options already in it stay.
     *
     * @param {HTMLSelectElement} select
     * @param {number|string|null} [current] Chosen value
     */
    fill(select, current = null) {
        const chosen = this.find(current);
        for (const one of this.#values) {
            const option = select.ownerDocument.createElement('option');
            option.value = String(one.id);
            option.textContent = one.label;
            option.selected = one === chosen;
            select.append(option);
        }
    }

    #get(value) {
        return this.find(value) ?? this.#fail(value);
    }

    #byKey(key) {
        return this.#values.find((one) => one.key === key) ?? this.#fail(key);
    }

    #fail(value) {
        throw new RangeError(`"${value}" is not allowed in ${this.name}. Allowed values: ${this.#values.map((one) => one.key).join(', ')}.`);
    }
}

globalThis.AtomAllowed = AtomAllowed;
