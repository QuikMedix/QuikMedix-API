<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Pay Co-Pay · QuikMedix</title>
@include('card.square_style')
</head>
<body>
<main>
  <h1>Co-pay for order #{{$order->id}}</h1>
  @if(!empty($success))
  <div class="notice ok" role="status">{{$success}}</div>
  @endif
  @if(!empty($error))
  <div class="notice bad" role="alert">{{$error}}</div>
  @endif
  @php($onFile = !empty($payment_account) && $payment_account->type == 'card' && !empty($payment_account->payment_profile_id))
  <div class="panel">
    @if($onFile)
    <h2 id="card-on-file">Customer's card: •••• {{substr($payment_account->card,-4)}}</h2>
    <p>Co-pay ${{number_format((float) $order->copay, 2)}}; charged with the 4% card fee: ${{number_format($amount, 2)}}.</p>
    <form method="POST" id="pay-copay" onsubmit="this.querySelector('button').disabled = true;">
      @csrf
      <input type="hidden" name="pay" value="1">
      <button type="submit">Charge ${{number_format($amount, 2)}} to this card</button>
    </form>
    @else
    <h2 id="no-card-on-file">The customer has no card on file</h2>
    <p>Add the customer's card below, then charge the co-pay (${{number_format($amount, 2)}} with the 4% card fee).</p>
    @endif
  </div>
  <div class="panel">
    <h2>{{ $onFile ? 'Replace the customer\'s card' : 'Add the customer\'s card' }}</h2>
    @include('card.square_form', ['button' => 'Save card'])
  </div>
</main>
</body>
</html>
