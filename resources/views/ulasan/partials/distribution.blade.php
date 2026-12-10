{{-- Rating distribution bars (5 to 1 stars). Expects $distribution [star => count] and $total. --}}
<div class="rating-distribution" data-testid="rating-distribution">
    @foreach ($distribution as $star => $count)
        @php($pct = $total > 0 ? round($count / $total * 100) : 0)
        <div class="rating-distribution-row">
            <span class="rating-distribution-label">{{ $star }} ★</span>
            <div class="category-progress-track"><div class="category-progress-fill" style="width: {{ $pct }}%"></div></div>
            <span class="rating-distribution-count" data-star="{{ $star }}">{{ $count }}</span>
        </div>
    @endforeach
</div>
