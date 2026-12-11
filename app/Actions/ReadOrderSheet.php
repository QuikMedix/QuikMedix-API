<?php

namespace App\Actions;

use App\Exceptions\UnreadableSheet;
use App\Support\OrderStatus;
use App\Support\PatientAddress;
use Illuminate\Support\Facades\DB;

/**
 * Checks an uploaded sheet of orders, row by row, and says what it would make: nothing is saved here.
 *
 * A row is one delivery to one customer. Rows for the same customer, address and delivery time
 * become one order. A row with something wrong is left out and reported with its row number.
 */
class ReadOrderSheet
{
    /** The most rows of orders one file may hold. Each address is looked up on the map. */
    public const int MOST_ROWS = 300;

    /**
     * The columns the sheet may have: what each is called on the screens, and the headings it is
     * recognised by, written without spaces, punctuation or capitals.
     */
    public const array COLUMNS = [
        'first_name' => ['First name', ['firstname', 'first', 'givenname', 'patientfirstname', 'customerfirstname', 'fname']],
        'last_name' => ['Last name', ['lastname', 'last', 'surname', 'familyname', 'patientlastname', 'customerlastname', 'lname']],
        'full_name' => ['Customer name', ['customername', 'patientname', 'name', 'customer', 'patient', 'fullname', 'recipient', 'recipientname']],
        'phone' => ['Phone', ['phone', 'phonenumber', 'phoneno', 'cell', 'cellphone', 'mobile', 'mobilephone', 'customerphone', 'patientphone', 'telephone', 'tel', 'contactnumber']],
        'address' => ['Delivery address', ['deliveryaddress', 'address', 'streetaddress', 'street', 'address1', 'addressline1', 'patientaddress', 'customeraddress', 'shippingaddress']],
        'apartment' => ['Apartment', ['apartment', 'apt', 'aptno', 'unit', 'suite', 'aptunit', 'aptsuite', 'address2', 'addressline2']],
        'city' => ['City', ['city', 'town']],
        'state' => ['State', ['state', 'st']],
        'zip' => ['ZIP', ['zip', 'zipcode', 'postalcode', 'postcode']],
        'rx' => ['RX numbers', ['rxnumbers', 'rxnumber', 'rx', 'rxno', 'rxnum', 'rxid', 'rxs', 'prescription', 'prescriptions', 'prescriptionnumber', 'prescriptionnumbers', 'prescriptionrxnumber', 'script', 'scriptnumber']],
        'refill' => ['Refill', ['refill', 'rf', 'rfno', 'refillnumber', 'refillno']],
        'rx_date' => ['RX date', ['rxdate', 'filldate', 'datefilled', 'filleddate', 'prescriptiondate']],
        'copay' => ['Copay', ['copay', 'copayment', 'copayamount', 'amountdue', 'patientpay', 'collect', 'amounttocollect']],
        'copay_paid' => ['Copay paid at pharmacy', ['copaypaidatpharmacy', 'copaypaid', 'paidatpharmacy', 'paid']],
        'bags' => ['Bags', ['bags', 'bag', 'bagcount', 'numberofbags', 'countbags', 'packages']],
        'fridge' => ['Refrigerated', ['refrigerated', 'fridge', 'cold', 'coldchain', 'refrigerate', 'refrigeration']],
        'id_check' => ['ID check', ['idcheck', 'idrequired', 'idverification', 'checkid', 'verifyid', 'id']],
        'delivery_time' => ['Delivery time', ['deliverytime', 'service', 'servicelevel', 'deliverytype', 'priority', 'speed']],
        'delivery_method' => ['Delivery option', ['deliveryoption', 'deliverymethod', 'dropoff', 'handoff']],
        'delivery_date' => ['Delivery date', ['deliverydate', 'deliveron', 'deliverdate']],
        'notes' => ['Notes', ['notes', 'note', 'specialinstructions', 'instructions', 'deliveryinstructions', 'deliverynotes', 'comments', 'comment']],
        'birth_date' => ['Date of birth', ['dateofbirth', 'dob', 'birthdate', 'birthday']],
        'email' => ['Email', ['email', 'emailaddress']],
    ];

    /** Other words for the delivery times, by the time's id. */
    private const array TIME_WORDS = [
        1 => ['nextday', 'next', 'tomorrow', 'standard'],
        2 => ['sameday', 'same', 'today'],
        3 => ['asap', 'rush'],
        4 => ['urgent', 'afterhours', 'urgentafterhours'],
    ];

    public function __construct(private GeocodeAddress $geocoder) {}

    /**
     * @param  array<int, list<string>>  $rows  the sheet's rows by row number, the heading row first
     * @param  array{delivery_time: int, delivery_method: int}  $defaults  what a row gets when its cell is empty
     * @return array{orders: list<array<string, mixed>>, problems: list<array{rows: list<int>, who: string, message: string}>, unused: list<string>, rows: int}
     *
     * @throws UnreadableSheet when the sheet has no heading row that can be matched
     */
    public function handle(int|string $pharmacyId, array $rows, array $defaults): array
    {
        $headingRow = array_key_first($rows);
        if ($headingRow === null) {
            throw new UnreadableSheet('This file is empty. Put the column headings in the first row and one delivery in each row under it.');
        }
        [$columns, $unused] = $this->columns($rows[$headingRow]);
        unset($rows[$headingRow]);
        if ($rows === []) {
            throw new UnreadableSheet('This file has the column headings and no rows under them.');
        }

        $times = $this->choices('delivery_times', self::TIME_WORDS);
        $methods = $this->choices('delivery_methods', []);
        $problems = [];
        $read = [];
        foreach ($rows as $number => $cells) {
            $values = [];
            foreach ($columns as $field => $index) {
                $values[$field] = trim((string) ($cells[$index] ?? ''));
            }
            [$order, $wrong] = $this->row($values, $defaults, $times, $methods);
            if ($wrong !== []) {
                $problems[] = ['rows' => [$number], 'who' => $this->who($values), 'message' => implode(' ', $wrong)];
            } else {
                $read[$number] = $order;
            }
        }

        $orders = $this->oneOrderPerDelivery($read, $problems);
        $orders = $this->placed($orders, $problems);
        $orders = $this->matched($pharmacyId, $orders, $problems);
        usort($problems, fn (array $a, array $b): int => $a['rows'][0] <=> $b['rows'][0]);

        return ['orders' => array_values($orders), 'problems' => $problems, 'unused' => $unused, 'rows' => count($rows)];
    }

    /**
     * An open order of this customer that already has one of these prescriptions, so that a file
     * uploaded twice, or a row typed twice, does not make a second delivery.
     *
     * @param  list<string>  $rxIds
     * @return object{id: int, rx_id: string}|null
     */
    public static function alreadyOrdered(int|string $pharmacyId, int|string $patientId, array $rxIds): ?object
    {
        return DB::table('rxs')->join('orders', 'orders.id', '=', 'rxs.order_id')
            ->where('orders.pharmacy_id', $pharmacyId)->where('orders.user_id', $patientId)->whereIn('rxs.rx_id', $rxIds)
            ->where('orders.statuse_id', '!=', OrderStatus::CANCELLED)
            ->where(fn ($open) => $open->whereNotIn('orders.statuse_id', [OrderStatus::DELIVERED, OrderStatus::RETURNED])
                // One delivered today is still today's delivery; a refill next month is a new one.
                ->orWhere(fn ($today) => $today->where('orders.statuse_id', OrderStatus::DELIVERED)->where('orders.delivery_date', '>=', now()->toDateString())))
            ->orderBy('orders.id')->first(['orders.id', 'rxs.rx_id']);
    }

    /**
     * The spellings a phone number may be stored in.
     *
     * @return list<string>
     */
    public static function phoneSpellings(string $phone): array
    {
        $digits = preg_replace('/\D/', '', $phone);

        return [$phone, $digits, '1'.$digits, '+1'.$digits, substr($digits, 0, 3).'-'.substr($digits, 3, 3).'-'.substr($digits, 6)];
    }

    /**
     * Which column holds what.
     *
     * @param  list<string>  $headings
     * @return array{0: array<string, int>, 1: list<string>} the columns found, and the headings that were not recognised
     */
    private function columns(array $headings): array
    {
        $columns = [];
        $unused = [];
        foreach ($headings as $index => $heading) {
            $plain = preg_replace('/[^a-z0-9]/', '', strtolower($heading));
            if ($plain === '') {
                continue;
            }
            $field = null;
            foreach (self::COLUMNS as $key => [, $names]) {
                if (in_array($plain, $names, true)) {
                    $field = $key;
                    break;
                }
            }
            if ($field === null || isset($columns[$field])) {
                $unused[] = $heading;
            } else {
                $columns[$field] = $index;
            }
        }

        $missing = [];
        if (! isset($columns['full_name']) && ! (isset($columns['first_name']) && isset($columns['last_name']))) {
            $missing[] = '"First name" and "Last name" (or one "Customer name")';
        }
        foreach (['phone', 'address', 'rx'] as $needed) {
            if (! isset($columns[$needed])) {
                $missing[] = '"'.self::COLUMNS[$needed][0].'"';
            }
        }
        if ($missing !== []) {
            $found = array_filter(array_map('trim', $headings), fn (string $heading): bool => $heading !== '');
            throw new UnreadableSheet('The first row has to name the columns, and '.(count($missing) === 1 ? 'this column is' : 'these columns are').' missing: '.implode(', ', $missing).'. '
                .($found === [] ? 'The first row is empty.' : 'The first row says: '.implode(', ', array_slice($found, 0, 25)).'.').' Download the template to see the headings.');
        }

        return [$columns, $unused];
    }

    /**
     * The names a delivery time or delivery option is recognised by.
     *
     * @param  array<int, list<string>>  $words
     * @return array{names: array<int, string>, ids: array<string, int>}
     */
    private function choices(string $table, array $words): array
    {
        $names = DB::table($table)->orderBy('id')->pluck('name', 'id')->all();
        $ids = [];
        foreach ($names as $id => $name) {
            $ids[(string) $id] = (int) $id;
            $ids[preg_replace('/[^a-z0-9]/', '', strtolower((string) $name))] = (int) $id;
            foreach ($words[$id] ?? [] as $word) {
                $ids[$word] ??= (int) $id;
            }
        }

        return ['names' => $names, 'ids' => $ids];
    }

    /**
     * One row, read and checked.
     *
     * @param  array<string, string>  $values  the row's cells by column
     * @return array{0: array<string, mixed>, 1: list<string>} the delivery the row asks for, and what is wrong with the row
     */
    private function row(array $values, array $defaults, array $times, array $methods): array
    {
        $wrong = [];
        $value = fn (string $field): string => $values[$field] ?? '';

        [$first, $last] = [$value('first_name'), $value('last_name')];
        if ($first === '' && $last === '' && $value('full_name') !== '') {
            [$first, $last] = $this->name($value('full_name'));
        }
        if ($first === '' || $last === '') {
            $wrong[] = 'Enter the first and the last name.';
        } elseif (mb_strlen($first) > 255 || mb_strlen($last) > 255) {
            $wrong[] = 'The name is too long.';
        }

        $digits = preg_replace('/\D/', '', $value('phone'));
        if (strlen($digits) === 11 && $digits[0] === '1') {
            $digits = substr($digits, 1);
        }
        $phone = strlen($digits) === 10 ? '('.substr($digits, 0, 3).') '.substr($digits, 3, 3).'-'.substr($digits, 6) : '';
        if ($phone === '') {
            $wrong[] = $value('phone') === '' ? 'Enter the phone number.' : 'The phone number "'.$value('phone').'" does not have ten digits.';
        }

        $address = $value('address');
        foreach (['city', 'state'] as $part) {
            if ($address !== '' && $value($part) !== '' && ! preg_match('/\b'.preg_quote($value($part), '/').'\b/i', $address)) {
                $address .= ', '.$value($part);
            }
        }
        if ($address === '') {
            $wrong[] = 'Enter the delivery address.';
        } elseif (mb_strlen($address) > 255) {
            $wrong[] = 'The delivery address is too long.';
        }
        $zip = $value('zip');
        if (preg_match('/^\d{3,4}$/', $zip)) {
            // Excel drops the zero a ZIP code starts with.
            $zip = str_pad($zip, 5, '0', STR_PAD_LEFT);
        }
        if ($zip !== '' && ! preg_match('/^\d{5}(-\d{4})?$/', $zip)) {
            $wrong[] = 'The ZIP code "'.$value('zip').'" is not five digits.';
        }
        $apartment = trim((string) preg_replace('/^(apartment|apt\.?|#)\s*/i', '', $value('apartment')));
        if (mb_strlen($apartment) > 25) {
            $wrong[] = 'The apartment is longer than 25 characters.';
        }

        [$rxs, $rxWrong] = $this->prescriptions($value('rx'), $value('refill'), $value('rx_date'));
        array_push($wrong, ...$rxWrong);

        $copayText = str_replace(['$', ',', ' '], '', $value('copay'));
        if ($copayText !== '' && (! is_numeric($copayText) || (float) $copayText < 0 || (float) $copayText >= 100000)) {
            $wrong[] = 'The copay "'.$value('copay').'" is not an amount.';
        }
        $bags = $value('bags') === '' ? 1 : (ctype_digit($value('bags')) ? (int) $value('bags') : 0);
        if ($bags < 1 || $bags > 10) {
            $wrong[] = 'Bags is a number from 1 to 10.';
        }
        $flags = [];
        foreach (['copay_paid', 'fridge', 'id_check'] as $flag) {
            $flags[$flag] = $this->yes($value($flag));
            if ($flags[$flag] === null) {
                $wrong[] = self::COLUMNS[$flag][0].': write Yes or No, not "'.$value($flag).'".';
            }
        }

        $time = $this->choice($value('delivery_time'), $times, $defaults['delivery_time']);
        if ($time === null) {
            $wrong[] = 'The delivery time "'.$value('delivery_time').'" is not one of: '.implode(', ', $times['names']).'.';
        }
        $method = $this->choice($value('delivery_method'), $methods, $defaults['delivery_method']);
        if ($method === null) {
            $wrong[] = 'The delivery option "'.$value('delivery_method').'" is not one of: '.implode(', ', $methods['names']).'.';
        }
        $date = $this->date($value('delivery_date'));
        if ($date === false) {
            $wrong[] = 'The delivery date "'.$value('delivery_date').'" is not a date.';
        } elseif ($date !== null && $date < now()->toDateString()) {
            $wrong[] = 'The delivery date '.$date.' has passed.';
        }
        if (mb_strlen($value('notes')) > 1000) {
            $wrong[] = 'The notes are longer than 1000 characters.';
        }

        // What is only kept for a new customer does not hold a delivery back.
        $remarks = [];
        $birth = $this->date($value('birth_date'));
        if ($birth === false || ($birth !== null && $birth >= now()->toDateString())) {
            $remarks[] = 'The date of birth "'.$value('birth_date').'" is not a date and is left out.';
            $birth = null;
        }
        $email = $value('email');
        if ($email !== '' && (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 191)) {
            $remarks[] = 'The e-mail "'.$email.'" is not an address and is left out.';
            $email = '';
        }

        return [[
            'first_name' => $first, 'last_name' => $last, 'phone' => $phone, 'address' => $address, 'apartment' => $apartment, 'zip' => $zip,
            'rxs' => $rxs, 'copay' => $copayText === '' ? 0.0 : round((float) $copayText, 2), 'copay_paid' => (bool) $flags['copay_paid'],
            'bags' => $bags, 'fridge' => (bool) $flags['fridge'], 'id_check' => (bool) $flags['id_check'],
            'delivery_time' => $time, 'delivery_method' => $method, 'delivery_date' => $date === false ? null : $date,
            'notes' => $value('notes'), 'birth_date' => $birth, 'email' => $email, 'remarks' => $remarks,
        ], $wrong];
    }

    /**
     * "Jane Doe" and "DOE, JANE" both name Jane Doe.
     *
     * @return array{0: string, 1: string} first and last name; an empty one when the cell has only one word
     */
    private function name(string $full): array
    {
        if (str_contains($full, ',')) {
            [$last, $first] = array_map('trim', explode(',', $full, 2));

            return [$first, $last];
        }
        $words = preg_split('/\s+/', trim($full));
        $last = count($words) > 1 ? array_pop($words) : '';

        return [implode(' ', $words), $last];
    }

    /**
     * The prescriptions of a row. rxs.rx_id holds "<RX#>-<Rf#>", as the order form stores it.
     *
     * @return array{0: list<array{rx_id: string, rx_date: ?string}>, 1: list<string>}
     */
    private function prescriptions(string $cell, string $refill, string $dateCell): array
    {
        $wrong = [];
        if ($refill !== '' && ! preg_match('/^\d{1,4}$/', $refill)) {
            $wrong[] = 'The refill "'.$refill.'" is not a number of up to 4 digits.';
            $refill = '';
        }
        $date = $this->date($dateCell);
        if ($date === false) {
            $wrong[] = 'The RX date "'.$dateCell.'" is not a date.';
            $date = null;
        }
        $rxs = [];
        $cell = (string) preg_replace('/\brx\s*(?:no\.?|number)?\s*[#:]*\s*/i', '', $cell);
        foreach (preg_split('/[\s,;|\/]+/', $cell, -1, PREG_SPLIT_NO_EMPTY) as $token) {
            if (! preg_match('/^#?([A-Za-z0-9]{1,15})(?:-(\d{1,4}))?$/', $token, $found)) {
                $wrong[] = 'The RX number "'.$token.'" is not readable: use up to 15 letters and digits, with a refill number after a hyphen.';

                continue;
            }
            $id = $found[1].'-'.($found[2] ?? $refill);
            $rxs[$id] = ['rx_id' => $id, 'rx_date' => $date];
        }
        if ($rxs === [] && $wrong === []) {
            $wrong[] = 'Enter at least one RX number.';
        }

        return [array_values($rxs), $wrong];
    }

    /** Yes, no, or null for a cell that says neither. An empty cell is a no. */
    private function yes(string $cell): ?bool
    {
        return match (strtolower($cell)) {
            'yes', 'y', 'true', '1', 'x', '✓', '✔' => true,
            '', 'no', 'n', 'false', '0', '-' => false,
            default => null,
        };
    }

    /**
     * @param  array{names: array<int, string>, ids: array<string, int>}  $choices
     * @return int|null the choice's id; the default for an empty cell; null for a word that is not a choice
     */
    private function choice(string $cell, array $choices, int $default): ?int
    {
        if ($cell === '') {
            return $default;
        }

        return $choices['ids'][preg_replace('/[^a-z0-9]/', '', strtolower($cell))] ?? null;
    }

    /**
     * A date cell as Y-m-d. Dates typed as text are read the American way, month first.
     *
     * @return string|false|null null for an empty cell, false for one that is not a date
     */
    private function date(string $cell): string|false|null
    {
        if ($cell === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T].*)?$/', $cell, $found)) {
            [$year, $month, $day] = [(int) $found[1], (int) $found[2], (int) $found[3]];
        } elseif (preg_match('/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2}|\d{4})$/', $cell, $found)) {
            [$month, $day, $year] = [(int) $found[1], (int) $found[2], (int) $found[3]];
            $year += $year < 100 ? ($year > (int) date('y') + 10 ? 1900 : 2000) : 0;
        } elseif (preg_match('/[a-z]{3}/i', $cell) && ($time = strtotime($cell)) !== false) {
            return date('Y-m-d', $time);
        } else {
            return false;
        }

        return checkdate($month, $day, $year) && $year >= 1900 ? sprintf('%04d-%02d-%02d', $year, $month, $day) : false;
    }

    /** Who a row is for, for the list of problems. */
    private function who(array $values): string
    {
        $name = trim(($values['first_name'] ?? '').' '.($values['last_name'] ?? '')) ?: ($values['full_name'] ?? '');

        return $name !== '' ? $name : (($values['phone'] ?? '') !== '' ? $values['phone'] : '—');
    }

    /** An address as two spellings of it compare: without capitals, punctuation or spacing. */
    private function plain(string $text): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($text));
    }

    /**
     * Rows for the same customer, address and delivery time become one order. A customer has one
     * delivery address, so a second address for the same phone is a problem, not a second order.
     *
     * @param  array<int, array<string, mixed>>  $read  the good rows by row number
     * @param  list<array<string, mixed>>  $problems
     * @return array<string, array<string, mixed>>
     */
    private function oneOrderPerDelivery(array $read, array &$problems): array
    {
        $orders = [];
        $addressOf = [];
        foreach ($read as $number => $row) {
            $place = $this->plain($row['address'].'|'.$row['zip']).'|'.$this->plain($row['apartment']);
            $addressOf[$row['phone']] ??= ['place' => $place, 'row' => $number];
            if ($addressOf[$row['phone']]['place'] !== $place) {
                $problems[] = ['rows' => [$number], 'who' => trim($row['first_name'].' '.$row['last_name']),
                    'message' => 'This row has another address for the phone number of row '.$addressOf[$row['phone']]['row'].'. A customer has one delivery address: correct one of the two rows.'];

                continue;
            }
            $key = implode('|', [$row['phone'], $row['delivery_time'], $row['delivery_method'], $row['delivery_date'] ?? '']);
            if (! isset($orders[$key])) {
                $orders[$key] = ['rows' => [$number]] + $row;

                continue;
            }
            $order = &$orders[$key];
            $order['rows'][] = $number;
            foreach ($row['rxs'] as $rx) {
                if (! in_array($rx['rx_id'], array_column($order['rxs'], 'rx_id'), true)) {
                    $order['rxs'][] = $rx;
                }
            }
            $order['copay'] = round($order['copay'] + $row['copay'], 2);
            $order['bags'] = max($order['bags'], $row['bags']);
            foreach (['copay_paid', 'fridge', 'id_check'] as $flag) {
                $order[$flag] = $order[$flag] || $row[$flag];
            }
            if ($row['notes'] !== '' && ! str_contains($order['notes'], $row['notes'])) {
                $order['notes'] = trim($order['notes'].' '.$row['notes']);
            }
            if ($this->plain($row['first_name'].$row['last_name']) !== $this->plain($order['first_name'].$order['last_name'])) {
                $order['also_for'][] = trim($row['first_name'].' '.$row['last_name']);
            }
            $order['remarks'] = array_values(array_unique([...$order['remarks'], ...$row['remarks']]));
            unset($order);
        }

        return $orders;
    }

    /**
     * Finds each order's address on the map. An address that is not found holds its order back.
     *
     * @param  array<string, array<string, mixed>>  $orders
     * @return array<string, array<string, mixed>>
     */
    private function placed(array $orders, array &$problems): array
    {
        $asked = fn (array $order): string => trim($order['address'].' '.$order['zip']);
        $found = $this->geocoder->lookupMany(array_values(array_map($asked, $orders)));
        foreach ($orders as $key => $order) {
            $place = $found[$asked($order)] ?? 'The address was not found on the map.';
            $zip = is_array($place) ? ($order['zip'] !== '' ? $order['zip'] : $place['zip']) : '';
            if (is_array($place) && $zip === '') {
                $place = 'The map found "'.$place['formatted_address'].'" without a ZIP code. Write the full street address, or fill in the ZIP column.';
            }
            if (is_string($place)) {
                $problems[] = ['rows' => $order['rows'], 'who' => trim($order['first_name'].' '.$order['last_name']), 'message' => $place];
                unset($orders[$key]);

                continue;
            }
            $orders[$key]['found_address'] = mb_substr($place['formatted_address'], 0, 255);
            $orders[$key]['location'] = $place['location'];
            $orders[$key]['zip'] = $zip;
        }

        return $orders;
    }

    /**
     * Finds the customer each order is for, by phone, and holds back what is already ordered.
     *
     * @param  array<string, array<string, mixed>>  $orders
     * @return array<string, array<string, mixed>>
     */
    private function matched(int|string $pharmacyId, array $orders, array &$problems): array
    {
        foreach ($orders as $key => $order) {
            $name = trim($order['first_name'].' '.$order['last_name']);
            $patient = DB::table('users')->where('pharmacy_id', $pharmacyId)->whereIn('phone', self::phoneSpellings($order['phone']))->orderBy('id')->first();
            if ($patient !== null && $patient->role !== 'user') {
                $problems[] = ['rows' => $order['rows'], 'who' => $name, 'message' => 'The phone number '.$order['phone'].' belongs to a staff account of this pharmacy, not to a customer.'];
                unset($orders[$key]);

                continue;
            }
            $orders[$key]['patient_id'] = $patient?->id;
            $orders[$key]['address_changes'] = false;
            if ($patient === null) {
                $orders[$key]['remarks'][] = 'New customer.';

                continue;
            }
            $onFile = trim($patient->name.' '.$patient->last_name);
            if ($this->plain($onFile) !== $this->plain($name)) {
                $orders[$key]['remarks'][] = 'This phone is '.$onFile.'\'s. The order is made under '.$onFile.', with "For '.$name.'" in its notes.';
                $orders[$key]['also_for'] = array_values(array_unique([$name, ...($order['also_for'] ?? [])]));
            }
            $already = self::alreadyOrdered($pharmacyId, $patient->id, array_column($order['rxs'], 'rx_id'));
            if ($already !== null) {
                $problems[] = ['rows' => $order['rows'], 'who' => $name, 'message' => 'RX '.rtrim($already->rx_id, '-').' is already on order #'.$already->id.' of this customer, so no second order is made.'];
                unset($orders[$key]);

                continue;
            }
            $suffix = in_array((int) ($patient->primary_address ?? 1), [2, 3], true) ? (string) $patient->primary_address : '';
            if (! $this->sameSpot(PatientAddress::primaryLocation($patient), $order['location'])
                || ($order['apartment'] !== '' && $this->plain($order['apartment']) !== $this->plain((string) $patient->{'apartment'.$suffix}))) {
                $old = trim((string) $patient->{'address'.$suffix}.(empty($patient->{'apartment'.$suffix}) ? '' : ' Apt '.$patient->{'apartment'.$suffix}));
                $orders[$key]['address_changes'] = true;
                $orders[$key]['remarks'][] = 'The customer\'s delivery address changes'.($old === '' ? '' : ' from "'.$old.'"').' to the one in this row.';
            }
        }

        return $orders;
    }

    /** Two "lat,lng" points within about ten metres of each other are the same address. */
    private function sameSpot(?string $one, string $other): bool
    {
        if ($one === null || ! str_contains($one, ',')) {
            return false;
        }
        [$a, $b] = [array_map('floatval', explode(',', $one)), array_map('floatval', explode(',', $other))];

        return abs($a[0] - $b[0]) < 0.0001 && abs($a[1] - $b[1]) < 0.0001;
    }
}
