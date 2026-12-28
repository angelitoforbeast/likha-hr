{{-- The photos picked in a .photo-tray. They stay in this browser until the request is sent. --}}
@push('scripts')
<script>
const photoTrays = {};
(function () {
    const MAX_PHOTOS = {{ \App\Services\RequestPhotos::MAX }};
    const MAX_SIDE = {{ \App\Services\RequestPhotos::MAX_SIDE }};
    const MAX_FILE = 10 * 1024 * 1024;
    // Ten photos of this size pass a server that takes 8 MB in one go (the PHP default).
    const TARGET = 700 * 1024;
    let lastUsed = 'ot';

    // A photo as a JPG of at most MAX_SIDE, upright and without its location.
    async function shrink(file) {
        const url = URL.createObjectURL(file);
        try {
            const img = new Image();
            img.src = url;
            await img.decode();
            const scale = Math.min(1, MAX_SIDE / Math.max(img.naturalWidth, img.naturalHeight));
            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(img.naturalWidth * scale));
            canvas.height = Math.max(1, Math.round(img.naturalHeight * scale));
            const context = canvas.getContext('2d');
            context.fillStyle = '#fff';
            context.fillRect(0, 0, canvas.width, canvas.height);
            context.drawImage(img, 0, 0, canvas.width, canvas.height);
            let blob = null;
            for (const quality of [.85, .7, .55, .4]) {
                blob = await new Promise(done => canvas.toBlob(done, 'image/jpeg', quality));
                if (blob && blob.size <= TARGET) break;
            }
            if (!blob) throw new Error('no picture');
            return blob;
        } finally {
            URL.revokeObjectURL(url);
        }
    }

    function makeTray(box) {
        const find = name => box.querySelector('[data-' + name + ']');
        const list = find('list'), note = find('note');
        let photos = [];   // { blob, url }
        let session = 0;   // a photo that finishes after the window was closed is not added to the next day
        let work = Promise.resolve();

        function say(text) {
            note.textContent = text || '';
            note.className = 'small mt-1 text-danger';
        }

        function draw() {
            list.innerHTML = '';
            photos.forEach(function (photo, n) {
                const item = document.createElement('div');
                item.className = 'photo-picked';
                const open = document.createElement('button');
                open.type = 'button';
                open.className = 'photo-thumb';
                open.dataset.photo = photo.url;
                open.setAttribute('aria-label', 'Open photo ' + (n + 1) + ' of ' + photos.length);
                const img = document.createElement('img');
                img.src = photo.url;
                img.alt = 'Photo ' + (n + 1);
                open.appendChild(img);
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'photo-remove';
                remove.innerHTML = '<i class="bi bi-x"></i> Remove';
                remove.setAttribute('aria-label', 'Remove photo ' + (n + 1));
                remove.addEventListener('click', function () {
                    URL.revokeObjectURL(photo.url);
                    photos.splice(photos.indexOf(photo), 1);
                    say('');
                    draw();
                });
                item.append(open, remove);
                list.appendChild(item);
            });
            box.dispatchEvent(new CustomEvent('photos', { detail: photos.length }));
        }

        async function take(files, mine) {
            const problems = new Set();
            for (const file of files) {
                if (mine !== session) return;
                if (photos.length >= MAX_PHOTOS) { problems.add('You can send up to ' + MAX_PHOTOS + ' photos.'); break; }
                if (file.size > MAX_FILE) { problems.add('Each photo can be up to 10 MB.'); continue; }
                try {
                    const blob = await shrink(file);
                    if (mine !== session) return;
                    photos.push({ blob: blob, url: URL.createObjectURL(blob) });
                    draw();
                } catch (e) {
                    // An iPhone HEIC photo on a browser that cannot read it, or not a picture at all.
                    problems.add('This file could not be opened as a photo. Use a JPG or PNG, or take a screenshot of it.');
                }
            }
            say(Array.from(problems).join(' '));
        }

        const tray = {
            box: box,
            add(files) {
                const mine = session;
                files = Array.from(files);
                say('');
                work = work.then(() => take(files, mine));
                return work;
            },
            // Waits for photos still being made smaller, then gives them all.
            async blobs() { await work; return photos.map(p => p.blob); },
            clear() {
                session++;
                photos.forEach(p => URL.revokeObjectURL(p.url));
                photos = [];
                say('');
                draw();
            },
        };

        [['pick', 'pick-btn'], ['camera', 'camera-btn']].forEach(function ([input, button]) {
            find(button).addEventListener('click', () => { lastUsed = box.dataset.tray; find(input).click(); });
            find(input).addEventListener('change', function () {
                const files = Array.from(this.files);
                this.value = '';
                tray.add(files);
            });
        });

        return tray;
    }

    document.querySelectorAll('.photo-tray').forEach(box => { photoTrays[box.dataset.tray] = makeTray(box); });

    // Ctrl+V anywhere in the open day adds the screenshot to the photos used last (the overtime box at first).
    document.addEventListener('paste', function (event) {
        if (!document.getElementById('detailModal').classList.contains('show')) return;
        const files = Array.from(event.clipboardData ? event.clipboardData.files : []).filter(f => f.type.startsWith('image/'));
        if (!files.length) return;
        let tray = photoTrays[lastUsed];
        if (!tray || !tray.box.offsetParent) tray = photoTrays.ot;
        if (tray.box.querySelector('[data-pick-btn]').disabled) return; // a locked date
        event.preventDefault();
        tray.add(files).then(() => tray.box.scrollIntoView({ block: 'nearest' }));
    });

    // Send values and photos in one go; a server or web server that says "too big" gets a plain answer.
    window.sendWithPhotos = function (url, values, blobs) {
        const body = new FormData();
        Object.entries(values).forEach(([key, value]) => body.append(key, value === true ? '1' : value));
        blobs.forEach((blob, n) => body.append('photos[]', blob, 'photo' + (n + 1) + '.jpg'));
        return fetch(url, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json' },
            body: body,
        }).then(function (reply) {
            if (reply.status === 413) {
                return { success: false, message: 'The photos are too big to send together. Remove some, send, then add the others to the waiting request.' };
            }
            return reply.json();
        });
    };
    window.resetPhotoTrays = function () {
        lastUsed = 'ot';
        Object.values(photoTrays).forEach(tray => tray.clear());
    };
})();
</script>
@endpush
