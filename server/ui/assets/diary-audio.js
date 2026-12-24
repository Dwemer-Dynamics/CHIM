// Play only the selected diary entry. The server chooses the text, voice and section boundaries.
window.ChimDiaryAudio = {
    create(apiRoot, onError) {
        let active = null;
        // Retire callbacks before releasing the media source. A late result cannot revive this selection.
        const stop = () => {
            if (!active) return;
            const {button, controller, audio, url} = active;
            active = null;
            controller.abort();
            audio.pause();
            audio.removeAttribute('src');
            audio.load();
            if (url) URL.revokeObjectURL(url);
            button.textContent = 'Play';
        };
        window.addEventListener('pagehide', stop);

        const toggle = (button, identity) => {
            const stopping = active?.button === button;
            stop();
            if (stopping) return;
            const controller = new AbortController();
            const audio = new Audio();
            const job = {button, controller, audio, url: null};
            active = job;
            const fail = (message, code) => {
                if (active !== job) return;
                stop();
                onError(message, code);
            };
            // Request the next section only on natural completion, never on Stop or a media error.
            const play = async part => {
                if (active !== job) return;
                button.textContent = 'Stop · Preparing…';
                try {
                    const response = await fetch(apiRoot + '/diary/audio', {
                        method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                        headers: {'Content-Type': 'application/json', 'X-Chim-Request': 'requested-diary'},
                        body: JSON.stringify({...identity, part}),
                    });
                    if (active !== job) return;
                    if (!response.ok) {
                        const error = await response.json();
                        fail(error.error || 'Voice unavailable.', error.code);
                        return;
                    }
                    const more = response.headers.get('X-Chim-More');
                    const blob = await response.blob();
                    if (active !== job) return;
                    if (blob.type !== 'audio/wav' || !['0', '1'].includes(more)) {
                        fail('Invalid diary audio.');
                        return;
                    }
                    if (job.url) URL.revokeObjectURL(job.url);
                    job.url = URL.createObjectURL(blob);
                    audio.onended = () => {
                        if (active !== job) return;
                        if (more === '1' && part < 31) play(part + 1);
                        else stop();
                    };
                    audio.src = job.url;
                    await audio.play();
                    if (active === job) button.textContent = 'Stop';
                } catch {
                    fail('Could not play this diary entry.');
                }
            };
            audio.onerror = () => fail('Could not play this diary entry.');
            play(0);
        };
        return {toggle, stop};
    },
};
