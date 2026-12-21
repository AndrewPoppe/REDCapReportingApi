// @ts-check
/**
 * Comparing a Project Housekeeping report with the manifest of the seeded server.
 */

/** Columns that hold semicolon-separated lists, in no particular order */
const LIST_COLUMNS = new Set(['project_users', 'project_design', 'project_userrights', 'enabled_external_modules']);

/**
 * A report value or manifest value in a form that can be compared: lists become sorted,
 * everything else a string or null.
 * @param {string} column
 * @param {any} value
 * @returns {string|null}
 */
function normalize(column, value) {
    if (LIST_COLUMNS.has(column)) {
        const items = Array.isArray(value) ? value : (value === null || value === undefined || value === '' ? [] : String(value).split(';'));
        return [...items].sort().join(';');
    }
    return value === null || value === undefined ? null : String(value);
}

/**
 * @typedef {{pid: string, column: string, expected: string|null, actual: string|null}} Mismatch
 */

/**
 * Compare some columns of the report with the manifest, for the seeded projects that are in
 * the report (whether projects are missing is a test of its own).
 * @param {Map<string, Record<string, any>>} rows report rows by project_id
 * @param {Record<string, Record<string, any>>} expected manifest projects by project_id
 * @param {string[]} columns
 * @param {(pid: string, expectedRow: Record<string, any>) => boolean} [include] which projects to compare
 * @returns {{compared: number, mismatches: Mismatch[]}}
 */
function compareColumns(rows, expected, columns, include = () => true) {
    /** @type {Mismatch[]} */
    const mismatches = [];
    let compared = 0;
    for (const [pid, expectedRow] of Object.entries(expected)) {
        const row = rows.get(pid);
        if (!row || !include(pid, expectedRow)) continue;
        compared += 1;
        for (const column of columns) {
            const want = normalize(column, expectedRow[column]);
            const got = normalize(column, row[column]);
            if (want !== got) mismatches.push({ pid, column, expected: want, actual: got });
        }
    }
    return { compared, mismatches };
}

/**
 * A readable summary of mismatches for an assertion message: how many per column, and the
 * first few examples.
 * @param {Mismatch[]} mismatches
 * @param {number} [examples]
 */
function describeMismatches(mismatches, examples = 8) {
    if (!mismatches.length) return 'no mismatches';
    /** @type {Record<string, number>} */
    const perColumn = {};
    for (const m of mismatches) perColumn[m.column] = (perColumn[m.column] || 0) + 1;
    const clip = (/** @type {string|null} */ s) => (s === null ? 'null' : JSON.stringify(s.length > 120 ? `${s.slice(0, 117)}...` : s));
    const lines = mismatches.slice(0, examples).map((m) => `  project ${m.pid} ${m.column}: expected ${clip(m.expected)}, got ${clip(m.actual)}`);
    return `${mismatches.length} mismatches ${JSON.stringify(perColumn)}\n${lines.join('\n')}`;
}

module.exports = { LIST_COLUMNS, normalize, compareColumns, describeMismatches };
