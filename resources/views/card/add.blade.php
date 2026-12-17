<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Your card · QuikMedix</title>
@include('card.square_style')
</head>
<body>
<main>
  <h1>Your card</h1>
  @if(!empty($success))
  <div class="notice ok" role="status">{{$success}}</div>
  @endif
  @if(!empty($error))
  <div class="notice bad" role="alert">{{$error}}</div>
  @endif
  @if(!empty($payment_account) && !empty($payment_account->card))
  <div class="panel">
    <span class="on-file" id="card-on-file">Card on file: •••• {{substr($payment_account->card,-4)}}</span>
    <form method="POST" id="remove-card" onsubmit="return confirm('Remove the card ending {{substr($payment_account->card,-4)}}? It can then not be charged.');">
      @csrf
      <input type="hidden" name="remove" value="1">
      <button type="submit" class="quiet">Remove card</button>
    </form>
  </div>
  @endif
  <div class="panel">
    <h2>{{ empty($payment_account) || empty($payment_account->card) ? 'Add a card' : 'Replace the card' }}</h2>
    @include('card.square_form', ['button' => 'Save card'])
  </div>
</main>
</body>
</html>
