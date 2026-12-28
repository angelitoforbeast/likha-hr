{{-- The photos of one overtime request as thumbnails. $photos: their addresses. A tap opens the photo viewer. --}}
<div class="photo-strip">
    @forelse($photos as $n => $url)
        <button type="button" class="photo-thumb" data-photo="{{ $url }}" aria-label="Open photo {{ $n + 1 }} of {{ count($photos) }}">
            <img src="{{ $url }}" alt="Photo {{ $n + 1 }}" loading="lazy">
        </button>
    @empty
        <span class="photo-none"><i class="bi bi-image"></i> No photo</span>
    @endforelse
</div>
