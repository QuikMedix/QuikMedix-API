<?php

namespace App\Actions;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class GeocodeAddress
{
    private const URL = 'https://maps.googleapis.com/maps/api/geocode/json';

    /**
     * Resolves an address to "lat,lng", reporting failures as a validation error on $field.
     */
    public function handle(string $address, string $field = 'address'): string
    {
        return $this->lookup($address, $field)['location'];
    }

    /**
     * Google's answer as it is, for the older pages that read results[0] themselves. When Google
     * cannot be reached or answers with something unreadable, the answer has no results.
     */
    public function response(?string $address): object
    {
        try {
            $answer = json_decode(Http::timeout(10)->get(self::URL, ['address' => $address, 'key' => config('app.googlemaps_apikey')])->body());
        } catch (ConnectionException) {
            $answer = null;
        }

        return is_object($answer) ? $answer : (object) ['status' => 'UNAVAILABLE', 'results' => []];
    }

    /**
     * Resolves an address to its "lat,lng" location and Google's formatted address.
     *
     * @return array{location: string, formatted_address: string}
     */
    public function lookup(?string $address, string $field = 'address'): array
    {
        $fail = fn (string $message) => throw ValidationException::withMessages([$field => $message]);

        if (trim((string) $address) === '') {
            $fail('Enter an address.');
        }

        if (!config('app.googlemaps_apikey')) {
            $fail('Address lookup is not configured. Ask an administrator to enable Google Maps.');
        }

        try {
            $response = Http::timeout(10)->get(self::URL, [
                'address' => $address,
                'key' => config('app.googlemaps_apikey'),
            ]);
        } catch (ConnectionException) {
            $fail('Address lookup is temporarily unavailable. Please try again.');
        }

        if ($response->json('status') === 'REQUEST_DENIED') {
            $fail('Address lookup is not authorized. Ask an administrator to enable the Geocoding API and check the Google Maps API key settings.');
        }

        $latitude = $response->json('results.0.geometry.location.lat');
        $longitude = $response->json('results.0.geometry.location.lng');

        if (!$response->successful() || $response->json('status') !== 'OK'
            || !is_numeric($latitude) || !is_numeric($longitude)) {
            $fail('We could not find this address. Check the street, city and ZIP code, or pick a suggestion from the list.');
        }

        return [
            'location' => $latitude.','.$longitude,
            'formatted_address' => (string) $response->json('results.0.formatted_address', $address),
        ];
    }

    /**
     * Resolves many addresses, ten at a time, for an import that would otherwise wait on each in turn.
     *
     * @param  list<string>  $addresses
     * @return array<string, array{location: string, formatted_address: string, zip: string}|string> by address: where it is, or why it was not found
     */
    public function lookupMany(array $addresses): array
    {
        $addresses = array_values(array_unique($addresses));
        if (! config('app.googlemaps_apikey')) {
            return array_fill_keys($addresses, 'Address lookup is not configured. Ask an administrator to enable Google Maps.');
        }
        $found = [];
        foreach (array_chunk($addresses, 10) as $chunk) {
            $answers = Http::pool(fn (Pool $pool): array => array_map(
                fn (string $address) => $pool->timeout(10)->get(self::URL, ['address' => $address, 'key' => config('app.googlemaps_apikey')]), $chunk));
            foreach ($chunk as $index => $address) {
                $answer = $answers[$index] ?? null;
                if (! $answer instanceof Response) {
                    $found[$address] = 'Address lookup is temporarily unavailable. Upload the file again in a minute.';

                    continue;
                }
                $latitude = $answer->json('results.0.geometry.location.lat');
                $longitude = $answer->json('results.0.geometry.location.lng');
                if ($answer->json('status') === 'REQUEST_DENIED') {
                    $found[$address] = 'Address lookup is not authorized. Ask an administrator to check the Google Maps API key settings.';
                } elseif (in_array($answer->json('status'), ['OVER_QUERY_LIMIT', 'OVER_DAILY_LIMIT', 'UNKNOWN_ERROR'], true) || ! $answer->successful()) {
                    $found[$address] = 'Address lookup is temporarily unavailable. Upload the file again in a minute.';
                } elseif ($answer->json('status') !== 'OK' || ! is_numeric($latitude) || ! is_numeric($longitude)) {
                    $found[$address] = 'The address was not found on the map. Check the street, city and ZIP code.';
                } else {
                    $zip = collect((array) $answer->json('results.0.address_components'))
                        ->first(fn ($part): bool => in_array('postal_code', (array) ($part['types'] ?? []), true))['short_name'] ?? '';
                    $found[$address] = ['location' => $latitude.','.$longitude, 'formatted_address' => (string) $answer->json('results.0.formatted_address', $address), 'zip' => (string) $zip];
                }
            }
        }

        return $found;
    }
}
