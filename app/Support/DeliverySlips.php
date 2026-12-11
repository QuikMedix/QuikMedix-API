<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The delivery slips pharmacies upload, kept with their orders in private storage.
 *
 * A slip names a patient and their prescriptions, so it is never in the public folder: it is read
 * through DeliverySlipController, for the order's own pharmacy and QuikMedix managers.
 */
class DeliverySlips
{
    public const string FOLDER = 'delivery-slips';

    /** Whether the database has the columns yet. Before the migration, orders are made from slips as before and the file is not kept. */
    public static function ready(): bool
    {
        if (! app()->bound(self::class.'.ready')) {
            app()->instance(self::class.'.ready', Schema::hasColumn('orders', 'slip_file'));
        }

        return app(self::class.'.ready');
    }

    /**
     * Puts an uploaded slip aside while its order is looked over on the review screen.
     *
     * @return string|null the word the review screen sends back with the order; null when slips are not kept yet
     */
    public static function setAside(UploadedFile $slip, int|string $userId): ?string
    {
        if (! self::ready()) {
            return null;
        }
        // Slips whose order was never saved are removed after a day.
        foreach (Storage::disk('local')->files(self::FOLDER.'/waiting') as $path) {
            if (Storage::disk('local')->lastModified($path) < now()->subDay()->getTimestamp()) {
                Storage::disk('local')->delete($path);
            }
        }
        $word = Str::random(40);
        Storage::disk('local')->putFileAs(self::FOLDER.'/waiting', $slip, $userId.'-'.$word.'.pdf');

        return $word;
    }

    /** Gives the slip that was set aside to the order made from it. Only the person who uploaded it can. */
    public static function attach(int|string $orderId, int|string $userId, ?string $word, ?string $name): void
    {
        if (! self::ready() || $word === null || ! preg_match('/^[A-Za-z0-9]{40}$/', $word)) {
            return;
        }
        $waiting = self::FOLDER.'/waiting/'.$userId.'-'.$word.'.pdf';
        if (! Storage::disk('local')->exists($waiting)) {
            return;
        }
        $kept = self::FOLDER.'/'.$orderId.'-'.Str::random(32).'.pdf';
        Storage::disk('local')->move($waiting, $kept);
        $name = trim((string) preg_replace('/[^A-Za-z0-9 ._()\-]+/', '_', basename((string) $name)));
        DB::table('orders')->where('id', $orderId)->update(['slip_file' => $kept, 'slip_name' => $name === '' ? null : mb_substr($name, 0, 150)]);
    }

    /**
     * An order's slip, for its page.
     *
     * @return object{id: int, pharmacy_id: int, statuse_id: int, slip_file: string, slip_name: ?string}|null null when the order has none
     */
    public static function of(int|string $orderId): ?object
    {
        $order = self::ready() ? DB::table('orders')->where('id', $orderId)->whereNotNull('slip_file')->first(['id', 'pharmacy_id', 'statuse_id', 'slip_file', 'slip_name']) : null;

        return $order !== null && Storage::disk('local')->exists($order->slip_file) ? $order : null;
    }

    /** The name a slip is downloaded under: the name it was uploaded with, marked as signed. */
    public static function downloadName(object $order, bool $signed): string
    {
        $base = pathinfo((string) ($order->slip_name ?? ''), PATHINFO_FILENAME) ?: 'delivery-slip-order-'.$order->id;

        return $base.($signed ? '-signed' : '').'.pdf';
    }
}
