{{-- The tabs of one hub section. $base is the section's address, $tabs is key => label, $tab is the one shown, $badges (optional) is key => count. --}}
<style>
    .hub-tabs { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 16px; }
    .hub-tabs a { padding: 10px 18px; border-radius: 6px; border: 1px solid #1a1a1a; color: #1a1a1a; background: #fff; font-weight: 600; font-size: 15px; }
    .hub-tabs a.active { background: #b9052c; border-color: #b9052c; color: #fff; }
    .hub-tabs a:hover { text-decoration: none; border-color: #b9052c; }
    .hub-tabs .hub-tab-count { display: inline-block; min-width: 22px; padding: 0 6px; margin-left: 6px; border-radius: 11px; background: #1a1a1a; color: #fff; font-size: 12px; text-align: center; }
    .hub-tabs a.active .hub-tab-count { background: #fff; color: #b9052c; }
    .hub-tile { border: 1px solid #e3e3e3; border-radius: 8px; padding: 16px; background: #fff; height: 100%; }
    .hub-tile .hub-number { font-size: 34px; font-weight: 700; line-height: 1.1; color: #1a1a1a; }
    .hub-tile.hub-alert .hub-number { color: #b9052c; }
    .hub-tile .hub-label { color: #555; font-size: 14px; }
    .hub-action { display: block; padding: 22px 16px; border-radius: 8px; background: #b9052c; color: #fff; font-size: 20px; font-weight: 700; text-align: center; }
    .hub-action:hover { color: #fff; background: #8f0422; text-decoration: none; }
    .hub-action.hub-action-dark { background: #1a1a1a; }
    .hub-action.hub-action-dark:hover { background: #000; }
    .hub-scan-box { font-size: 22px; height: 56px; }
    .hub-big { font-size: 64px; font-weight: 800; line-height: 1; color: #1a1a1a; }
    .hub-big.hub-good { color: #0f7550; }
    .hub-big.hub-bad { color: #b9052c; }
    .hub-bin { font-size: 28px; font-weight: 800; }
</style>
<div class="hub-tabs" role="tablist">
    @foreach($tabs as $key => $label)
    <a href="{{ $base }}?tab={{ $key }}" class="{{ $tab === $key ? 'active' : '' }}" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" data-hub-tab="{{ $key }}">{{ $label }}@isset($badges[$key])@if($badges[$key] > 0)<span class="hub-tab-count">{{ $badges[$key] }}</span>@endif @endisset</a>
    @endforeach
</div>
