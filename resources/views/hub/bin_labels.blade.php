<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Bin labels</title>
    <style>
        body { font-family: Arial, Helvetica, sans-serif; color: #1a1a1a; margin: 16px; }
        .labels { display: flex; flex-wrap: wrap; gap: 12px; }
        .label { width: 260px; border: 3px solid #1a1a1a; border-radius: 8px; padding: 12px; text-align: center; page-break-inside: avoid; break-inside: avoid; }
        .label .code { font-size: 64px; font-weight: 800; line-height: 1; }
        .label .hub { font-size: 14px; margin-top: 6px; }
        .label .bar { height: 10px; background: #b9052c; margin: 0 -12px 10px; border-radius: 4px 4px 0 0; }
        .hint { margin-bottom: 16px; }
        @media print { .hint { display: none; } body { margin: 0; } }
    </style>
</head>
<body>
    <p class="hint">One label a bin. Print this page and fix each label where a scanner can read it. <button type="button" onclick="window.print()">Print</button></p>
    <div class="labels">
        @forelse($bins as $bin)
        <div class="label" data-label="{{ $bin->code }}">
            <div class="bar"></div>
            <div class="code">{{ $bin->code }}</div>
            <img src="data:image/png;base64,{{ DNS2D::getBarcodePNG('BIN-'.$bin->code, 'QRCODE', 8, 8, [0, 0, 0], [255, 255, 255]) }}" alt="BIN-{{ $bin->code }}" width="200" height="200">
            <div class="hub">{{ $bin->hub }}@if($bin->shelf) · {{ $bin->shelf }}@endif</div>
        </div>
        @empty
        <p>No bins are set up. Add them under Hub Settings, Bin Configuration.</p>
        @endforelse
    </div>
</body>
</html>
