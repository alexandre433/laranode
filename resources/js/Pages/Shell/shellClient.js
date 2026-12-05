export function b64ToBytes(b64) {
    const bin = atob(b64);
    const out = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out;
}

export function csrfHeaders() {
    const m = typeof document !== 'undefined' ? document.querySelector('meta[name="csrf-token"]') : null;
    return {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...(m ? { 'X-CSRF-TOKEN': m.getAttribute('content') } : {}),
    };
}
