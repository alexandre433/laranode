import { describe, expect, test } from 'vitest';
import { b64ToBytes, csrfHeaders } from './shellClient';

describe('shellClient', () => {
    test('b64ToBytes keeps raw bytes (terminal escape codes, non-utf8)', () => {
        const bytes = b64ToBytes(btoa(String.fromCharCode(27, 91, 51, 49, 109, 255)));
        expect(Array.from(bytes)).toEqual([27, 91, 51, 49, 109, 255]);
    });

    test('sends the XSRF cookie so Laravel accepts the shell POST and DELETE (419 without it)', () => {
        document.cookie = 'XSRF-TOKEN=abc%3D';
        expect(csrfHeaders()['X-XSRF-TOKEN']).toBe('abc=');
    });
});
