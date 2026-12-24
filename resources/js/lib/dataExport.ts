export type DataExport = {
    id: number;
    state: 'preparing' | 'ready' | 'failed';
    size: number | null;
    created_at: string;
    expires_at: string | null;
};

/** Such as `340 KB` or `2,5 MB`. */
export function formatSize(bytes: number): string {
    const kilobytes = Math.max(1, Math.round(bytes / 1024));

    return kilobytes < 1024
        ? `${kilobytes} KB`
        : `${(bytes / 1024 / 1024).toLocaleString('pt-PT', { maximumFractionDigits: 1 })} MB`;
}
