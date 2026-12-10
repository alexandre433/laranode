export function b64ToBytes(b64) {
    const bin = atob(b64);
    const out = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out;
}

export function csrfHeaders() {
    const prefix = 'XSRF-TOKEN=';
    const cookie = typeof document !== 'undefined' ? document.cookie.split('; ').find((c) => c.startsWith(prefix)) : null;
    return {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...(cookie ? { 'X-XSRF-TOKEN': decodeURIComponent(cookie.slice(prefix.length)) } : {}),
    };
}
