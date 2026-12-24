/**
 * Reads a bounded ZIP of voice samples in the browser. Only decoded audio files
 * are passed to the usual upload flow, which verifies their format and voice ID.
 */
window.ChimStudioArchive = async (file) => {
    const maxArchive = 32 * 1024 * 1024;
    const maxSample = 4 * 1024 * 1024;
    const maxEntries = 500;
    const maxVoices = 100;
    if (file.size > maxArchive) throw new Error('Choose a ZIP under 32 MiB.');
    const bytes = new DataView(await file.arrayBuffer());
    const u16 = (offset) => bytes.getUint16(offset,true);
    const u32 = (offset) => bytes.getUint32(offset,true);
    const invalid = () => new Error('The ZIP format is incomplete or unsupported.');
    let footer = bytes.byteLength - 22;
    const earliest = Math.max(0,footer - 65535);
    while (footer >= earliest && (u32(footer) !== 0x06054b50 || footer + 22 + u16(footer + 20) !== bytes.byteLength)) footer--;
    if (footer < earliest || u16(footer + 4) !== 0 || u16(footer + 6) !== 0 || u16(footer + 8) !== u16(footer + 10)) throw invalid();
    const entries = u16(footer + 10);
    const centralSize = u32(footer + 12);
    const centralStart = u32(footer + 16);
    const centralEnd = centralStart + centralSize;
    if (entries > maxEntries || centralEnd > footer) throw invalid();

    const decoder = new TextDecoder();
    const files = [];
    let total = 0;
    let cursor = centralStart;
    for (let index = 0; index < entries; index++) {
        if (cursor + 46 > centralEnd || u32(cursor) !== 0x02014b50) throw invalid();
        const nameLength = u16(cursor + 28);
        const next = cursor + 46 + nameLength + u16(cursor + 30) + u16(cursor + 32);
        if (next > centralEnd) throw invalid();
        const name = decoder.decode(new Uint8Array(bytes.buffer,cursor + 46,nameLength)).split(/[\\/]/).pop();
        const flags = u16(cursor + 8);
        const method = u16(cursor + 10);
        const packed = u32(cursor + 20);
        const unpacked = u32(cursor + 24);
        const header = u32(cursor + 42);
        cursor = next;
        if (!/\.(wav|fuz|xwm)$/i.test(name)) continue;
        if ((flags & 0x2041) !== 0 || ![0,8].includes(method)
            || header + 30 > centralStart || u32(header) !== 0x04034b50 || u16(header + 8) !== method) throw invalid();
        const start = header + 30 + u16(header + 26) + u16(header + 28);
        if (start + packed > centralStart) throw invalid();
        total += unpacked;
        if (unpacked < 1 || unpacked > maxSample || total > maxArchive || files.length === maxVoices) {
            throw new Error('Use at most 100 voices, 4 MiB per voice and 32 MiB total.');
        }
        const compressed = file.slice(start,start + packed);
        if (method === 0) {
            if (packed !== unpacked) throw invalid();
            files.push(new File([compressed],name));
            continue;
        }
        if (typeof DecompressionStream !== 'function') throw new Error('This browser cannot read compressed ZIP files.');
        const reader = compressed.stream().pipeThrough(new DecompressionStream('deflate-raw')).getReader();
        const chunks = [];
        let decoded = 0;
        try {
            for (;;) {
                const {done,value} = await reader.read();
                if (done) break;
                decoded += value.byteLength;
                if (decoded > unpacked) throw invalid();
                chunks.push(value);
            }
        } finally {
            await reader.cancel().catch(() => {});
            reader.releaseLock();
        }
        if (decoded !== unpacked) throw invalid();
        files.push(new File(chunks,name));
    }
    if (cursor !== centralEnd) throw invalid();
    if (!files.length) throw new Error('The ZIP contains no WAV, FUZ or XWM files.');
    return files;
};
