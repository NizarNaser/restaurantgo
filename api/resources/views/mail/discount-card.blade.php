@php($png = \App\Services\DiscountCardDeliveryService::qrPng($card))
<!doctype html>
<html lang="{{ $isArabic ? 'ar' : 'en' }}" dir="{{ $isArabic ? 'rtl' : 'ltr' }}">
<body style="margin:0;padding:24px;background:#f5f5f5;font-family:Arial,Helvetica,sans-serif;color:#222;">
  <div style="max-width:480px;margin:0 auto;background:#fff;border-radius:12px;padding:24px;text-align:center;">
    <h2 style="margin:0 0 8px;color:#ff4757;">{{ $restaurantName }}</h2>
    @if ($isArabic)
      <p>مرحباً {{ $card->customer_name }}،</p>
      <p>تم تفعيل بطاقة الخصم الخاصة بك. اعرض هذا الباركود على النادل أو البارمن عند الدفع ليُضاف {{ rtrim(rtrim($card->discount_percentage, '0'), '.') }}% من فاتورتك إلى رصيدك.</p>
    @else
      <p>Hi {{ $card->customer_name }},</p>
      <p>Your discount card is active. Show this barcode to your waiter or bartender when you pay, and {{ rtrim(rtrim($card->discount_percentage, '0'), '.') }}% of your bill is added to your balance.</p>
    @endif
    <img src="{{ $message->embedData($png, 'discount-card.png', 'image/png') }}" alt="QR" width="240" height="240" style="display:block;margin:16px auto;">
    <p style="font-family:monospace;color:#666;">{{ $card->card_number }}</p>
    <p><a href="{{ $card->card_url }}" style="color:#ff4757;">{{ $isArabic ? 'فتح البطاقة' : 'Open your card' }}</a></p>
  </div>
</body>
</html>
