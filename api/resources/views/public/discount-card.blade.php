<!doctype html>
<html lang="{{ $isArabic ? 'ar' : 'en' }}" dir="{{ $isArabic ? 'rtl' : 'ltr' }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>{{ $restaurantName }} — {{ $isArabic ? 'بطاقة الخصم' : 'Discount card' }}</title>
  <style>
    body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f5f5f5;font-family:system-ui,Arial,sans-serif;color:#222;padding:16px;box-sizing:border-box}
    .card{background:#fff;border-radius:16px;padding:24px;max-width:360px;width:100%;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,.06)}
    h1{font-size:20px;margin:0 0 4px;color:#ff4757}
    .qr svg{width:100%;height:auto;max-width:280px}
    .muted{color:#777;font-size:14px}
    .balance{font-size:22px;font-weight:700;margin:8px 0}
  </style>
</head>
<body>
  <div class="card">
    <h1>{{ $restaurantName }}</h1>
    <p class="muted">{{ $card->customer_name }}</p>
    @if ($card->is_active)
      <div class="qr">{!! $svg !!}</div>
      <p class="muted" style="font-family:monospace">{{ $card->card_number }}</p>
      <p class="muted">{{ $isArabic ? 'الرصيد الحالي' : 'Current balance' }}</p>
      <p class="balance">{{ number_format((float) $card->accumulated_balance, 2) }} {{ $card->tenant?->default_currency }}</p>
      <p class="muted">{{ $isArabic ? 'اعرض هذا الباركود عند الدفع.' : 'Show this barcode when you pay.' }}</p>
    @else
      <p>{{ $isArabic ? 'هذه البطاقة غير مفعّلة حالياً.' : 'This card is currently inactive.' }}</p>
    @endif
  </div>
</body>
</html>
