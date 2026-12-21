export type CsvCell = string | number | null | undefined | { kind: 'number' | 'id'; value: string | null | undefined };
export const csvNumber = (value: string | number | null | undefined): CsvCell => ({ kind: 'number', value: value == null ? null : String(value) });
export const csvId = (value: string | null | undefined): CsvCell => ({ kind: 'id', value });
export function csvCell(value: CsvCell): string {
    const kind = typeof value === 'object' && value !== null ? value.kind : 'text';
    const raw = typeof value === 'object' && value !== null ? value.value : value;
    let text = raw === null || raw === undefined ? '' : String(raw);
    if (kind === 'number' && text) {
        const normalized = text.replaceAll(',', '');
        if (/^-?\d+(?:\.\d+)?$/.test(normalized)) {
            text = normalized;
            if (normalized.replace(/[-.]/g, '').replace(/^0+/, '').length > 15) text = `'${text}`;
        } else text = `'${text}`;
    } else if (text && (kind === 'id' || /^[\s\u0000-\u001f]*[=+\-@]/.test(text))) text = `'${text}`;
    const safe = text;
    return `"${safe.replaceAll('"', '""')}"`;
}
export function makeCsv(rows: CsvCell[][]): string {
    return '\uFEFF' + rows.map(row => row.map(csvCell).join(',')).join('\r\n') + '\r\n';
}
export function downloadCsv(filename: string, rows: CsvCell[][]): void {
    const safe = filename.replace(/[^a-zA-Z0-9_-]/g, '_').slice(0, 80) || 'finance';
    const url = URL.createObjectURL(new Blob([makeCsv(rows)], { type: 'text/csv;charset=utf-8' }));
    const link = document.createElement('a'); link.href = url; link.download = `${safe}.csv`; link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}
