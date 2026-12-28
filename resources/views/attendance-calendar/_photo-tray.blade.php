{{-- Photos picked but not sent yet: pick, take, paste, look, remove. $tray: its name in the page script (photoTrays). --}}
<div class="photo-tray" data-tray="{{ $tray }}">
    <input type="file" class="d-none" data-pick accept="image/jpeg,image/png,image/webp" multiple tabindex="-1" aria-hidden="true">
    <input type="file" class="d-none" data-camera accept="image/jpeg,image/png,image/webp" capture="environment" tabindex="-1" aria-hidden="true">
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <button type="button" class="btn btn-sm btn-outline-primary" data-pick-btn><i class="bi bi-images"></i> Add photos</button>
        <button type="button" class="btn btn-sm btn-outline-primary photo-camera-btn" data-camera-btn><i class="bi bi-camera"></i> Take photo</button>
        <span class="small text-muted photo-paste-hint">or paste a screenshot (Ctrl+V)</span>
    </div>
    <div class="photo-strip" data-list></div>
    <div class="small mt-1" data-note role="status" aria-live="polite"></div>
</div>
