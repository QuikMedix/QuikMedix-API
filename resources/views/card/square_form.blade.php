{{--
  A card typed into Square's own form: only Square's one-time token is posted, with the name and
  billing address. Needs $squareScript, $button and $holder (a users row to start the fields from, or null).
--}}
<div class="notice bad" role="alert" id="form-problem" hidden></div>
<form method="POST" id="save-card">
  @csrf
  <input type="hidden" name="card" id="card-token">
  <label>Card</label>
  <div id="card-container"></div>
  <label for="name">Name on the card</label>
  <input type="text" id="name" name="name" autocomplete="cc-name" required value="{{ old('name', trim(($holder->name ?? '').' '.($holder->last_name ?? ''))) }}">
  <label for="address">Billing address</label>
  <input type="text" id="address" name="address" autocomplete="street-address" required value="{{ old('address', $holder->address ?? '') }}">
  <label for="zip">Billing ZIP code</label>
  <input type="text" id="zip" name="zip" autocomplete="postal-code" inputmode="numeric" required value="{{ old('zip', $holder->zip ?? '') }}">
  <button type="submit" id="save-button" disabled>{{ $button }}</button>
</form>
<p class="small">The card is typed into Square's secure form: QuikMedix does not see or keep the card number. Saving a card places a $1 charge to confirm it and refunds it right away.</p>
<script src="{{ $squareScript }}"></script>
<script>
  (async function () {
    const form = document.getElementById('save-card');
    const button = document.getElementById('save-button');
    const problem = document.getElementById('form-problem');
    const say = function (message) { problem.textContent = message; problem.hidden = false; };

    if (!window.Square) { say('The card form could not load. Check your connection and open this page again.'); return; }
    let card;
    try {
      card = await window.Square.payments(@json(config('app.SQUARE_APPLICATION_ID')), @json(config('app.SQUARE_LOCATION_ID'))).card();
      await card.attach('#card-container');
    } catch (e) {
      say('The card form could not load. Close this window and open it again.');
      return;
    }
    button.disabled = false;

    form.addEventListener('submit', async function (event) {
      if (document.getElementById('card-token').value) { return; }
      event.preventDefault();
      problem.hidden = true;
      button.disabled = true;
      try {
        const result = await card.tokenize();
        if (result.status !== 'OK') { throw new Error('refused'); }
        document.getElementById('card-token').value = result.token;
        form.submit();
      } catch (e) {
        button.disabled = false;
        say('Check the card number, expiry date, security code and ZIP code.');
      }
    });
  })();
</script>
