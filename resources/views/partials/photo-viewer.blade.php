{{-- Opens the photos of a .photo-strip large, one at a time. Included once on a page that shows photos. --}}
<style>
    .photo-strip { display: flex; flex-wrap: wrap; gap: .4rem; margin-top: .35rem; }
    .photo-thumb { width: 72px; height: 72px; padding: 0; border: 1px solid #ced4da; border-radius: 6px; background: #e9ecef; overflow: hidden; }
    .photo-thumb img { width: 100%; height: 100%; object-fit: cover; object-position: top; display: block; font-size: .7rem; }
    .photo-thumb:hover, .photo-thumb:focus-visible { border-color: #0d6efd; box-shadow: 0 0 0 2px rgba(13, 110, 253, .35); outline: 0; }
    .photo-none { font-size: .85rem; color: #6c757d; }
    #photoViewer { width: 100vw; height: 100vh; height: 100dvh; max-width: none; max-height: none; margin: 0; padding: 0; border: 0; background: #111; color: #fff; overflow: hidden; }
    #photoViewer::backdrop { background: transparent; }
    #photoViewer[open] { display: grid; grid-template-rows: auto minmax(0, 1fr) auto; }
    #photoViewer .pv-bar { display: flex; justify-content: space-between; align-items: center; gap: .5rem; padding: .5rem .75rem; }
    #photoViewer .pv-stage { display: flex; align-items: center; justify-content: center; min-width: 0; min-height: 0; padding: 0 .5rem; }
    #photoViewer .pv-stage img { max-width: 100%; max-height: 100%; object-fit: contain; }
    #photoViewer .btn { min-width: 44px; min-height: 44px; }
</style>

<dialog id="photoViewer" aria-label="Photo">
    <div class="pv-bar">
        <span id="pvCount" aria-live="polite"></span>
        <button type="button" class="btn btn-outline-light" id="pvClose"><i class="bi bi-x-lg"></i> Close</button>
    </div>
    <div class="pv-stage">
        <img id="pvImage" alt="">
        <span id="pvMissing" hidden>This photo could not be opened.</span>
    </div>
    <div class="pv-bar">
        <button type="button" class="btn btn-outline-light" id="pvPrev"><i class="bi bi-chevron-left"></i> Previous</button>
        <button type="button" class="btn btn-outline-light" id="pvNext">Next <i class="bi bi-chevron-right"></i></button>
    </div>
</dialog>

@push('scripts')
<script>
(function () {
    // A <dialog> opened with showModal() lies above everything, also above an open Bootstrap window.
    const viewer = document.getElementById('photoViewer');
    const image = document.getElementById('pvImage');
    const missing = document.getElementById('pvMissing');
    const prev = document.getElementById('pvPrev');
    const next = document.getElementById('pvNext');
    let photos = [];
    let at = 0;

    function show(index) {
        at = Math.max(0, Math.min(photos.length - 1, index));
        missing.hidden = true;
        image.hidden = false;
        image.src = photos[at];
        image.alt = 'Photo ' + (at + 1) + ' of ' + photos.length;
        document.getElementById('pvCount').textContent = image.alt;
        prev.style.visibility = at > 0 ? '' : 'hidden';
        next.style.visibility = at < photos.length - 1 ? '' : 'hidden';
    }

    document.addEventListener('click', function (event) {
        const thumb = event.target.closest('.photo-thumb[data-photo]');
        if (!thumb) return;
        const all = Array.from(thumb.closest('.photo-strip').querySelectorAll('.photo-thumb[data-photo]'));
        photos = all.map(t => t.dataset.photo);
        viewer.showModal();
        show(all.indexOf(thumb));
    });
    image.addEventListener('error', function () { image.hidden = true; missing.hidden = false; });
    prev.addEventListener('click', () => show(at - 1));
    next.addEventListener('click', () => show(at + 1));
    document.getElementById('pvClose').addEventListener('click', () => viewer.close());
    viewer.addEventListener('close', () => image.removeAttribute('src'));
    viewer.addEventListener('click', function (event) {
        if (event.target.classList.contains('pv-stage')) viewer.close();
    });
    viewer.addEventListener('keydown', function (event) {
        if (event.key === 'ArrowLeft') show(at - 1);
        if (event.key === 'ArrowRight') show(at + 1);
    });

    // A swipe on a phone.
    let startX = null;
    viewer.addEventListener('touchstart', e => { startX = e.touches.length === 1 ? e.touches[0].clientX : null; }, { passive: true });
    viewer.addEventListener('touchend', function (e) {
        if (startX === null) return;
        const moved = e.changedTouches[0].clientX - startX;
        if (Math.abs(moved) > 50) show(at + (moved < 0 ? 1 : -1));
        startX = null;
    });
})();
</script>
@endpush
