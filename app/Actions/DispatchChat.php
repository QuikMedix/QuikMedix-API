<?php

namespace App\Actions;

use App\Enums\Role;
use App\Models\ChMessage;
use App\Models\User;
use App\Support\Notifications;
use Chatify\Facades\ChatifyMessenger as Chatify;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The driver app's chat with dispatch. It is the same Internal chat the dashboard has: a
 * dispatcher sees the driver there and answers there.
 *
 * To the driver, dispatch is one conversation. Behind it every dispatcher has their own thread
 * with the driver, so what the driver writes goes to every active dispatcher, as a delivery
 * report does, and the copies are shown to the driver once. An answer reaches the driver from
 * whichever dispatcher wrote it.
 */
class DispatchChat
{
    /** The driver's messages may be this long. */
    public const int MAX_LENGTH = 2000;

    /** The app is given the latest messages, this many. */
    public const int LIMIT = 200;

    public const string NO_DISPATCHER = 'No dispatcher is available in chat right now. Please call the office.';

    /** Copies of one message are written one after another; the same words within this time are one message. */
    private const int SAME_MESSAGE_SECONDS = 10;

    /**
     * @return array{messages: list<array<string, mixed>>, unread: int, can_send: bool}
     */
    public static function thread(User $driver): array
    {
        $staff = self::dispatchStaff();
        $rows = self::between($driver, array_keys($staff))->orderByDesc('created_at')->orderByDesc('id')->limit(self::LIMIT * max(1, count($staff)))->get()->reverse()->values();

        $messages = [];
        $lastCopy = [];
        foreach ($rows as $row) {
            $mine = (int) $row->from_id === (int) $driver->id;
            $sent = $row->created_at ?? Carbon::now();
            if ($mine) {
                // One message of the driver's, copied to each dispatcher: shown once, read when any of them has read it.
                $key = sha1((string) $row->body.'|'.(string) $row->attachment);
                if (isset($lastCopy[$key]) && $sent->diffInSeconds($lastCopy[$key]['at'], true) <= self::SAME_MESSAGE_SECONDS) {
                    $messages[$lastCopy[$key]['index']]['seen'] = $messages[$lastCopy[$key]['index']]['seen'] || (bool) $row->seen;

                    continue;
                }
                $lastCopy[$key] = ['index' => count($messages), 'at' => $sent];
            }
            $messages[] = self::message($row, $mine, $mine ? 'You' : ($staff[(int) $row->from_id] ?? 'Dispatch'));
        }

        return [
            'messages' => array_slice($messages, -self::LIMIT),
            'unread' => self::unread($driver),
            'can_send' => RequestDispatchApproval::reviewerIds() !== [],
        ];
    }

    /** How many messages from dispatch the driver has not opened. */
    public static function unread(User $driver): int
    {
        return ChMessage::query()->where('to_id', $driver->id)->whereIn('from_id', array_keys(self::dispatchStaff()))->where('seen', 0)->count();
    }

    /** The driver has the chat open: what dispatch wrote is read. */
    public static function markRead(User $driver): void
    {
        ChMessage::query()->where('to_id', $driver->id)->whereIn('from_id', array_keys(self::dispatchStaff()))->where('seen', 0)->update(['seen' => 1]);
    }

    /**
     * The driver writes to dispatch: a copy to every active dispatcher's chat.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public static function send(User $driver, string $text): array
    {
        $recipients = RequestDispatchApproval::reviewerIds();
        if ($recipients === []) {
            return [409, ['message' => self::NO_DISPATCHER, 'errors' => 'Conflict']];
        }
        $at = Carbon::now();
        $copies = DB::transaction(function () use ($driver, $recipients, $text, $at): array {
            $copies = [];
            foreach ($recipients as $recipient) {
                $copy = new ChMessage;
                $copy->from_id = $driver->id;
                $copy->to_id = $recipient;
                // The dashboard's chat stores its text escaped and shows it as stored.
                $copy->body = htmlentities($text, ENT_QUOTES, 'UTF-8');
                $copy->created_at = $at;
                $copy->updated_at = $at;
                $copy->save();
                $copies[] = $copy;
            }

            return $copies;
        });
        foreach ($copies as $copy) {
            self::showOnDashboard($copy);
        }

        // The copy the conversation shows for this message: the first by id.
        usort($copies, fn (ChMessage $a, ChMessage $b): int => strcmp((string) $a->id, (string) $b->id));

        return [201, ['message' => self::message($copies[0], true, 'You')]];
    }

    /**
     * A dispatcher answered a driver in the dashboard's chat: the driver's phone is told. The
     * push goes through a third party, so it never carries the words of the message.
     */
    public static function tellDriver(int|string $from, int|string $to): void
    {
        try {
            $driver = DB::table('users')->where('id', $to)->where('role', Role::Driver->value)->first();
            if ($driver !== null && isset(self::dispatchStaff()[(int) $from])) {
                Notifications::pushToApp($driver, 'QuikMedix dispatch', 'You have a new message from dispatch. Open the app to read it.');
            }
        } catch (Throwable $problem) {
            // The message is saved and waits in the chat; a push outage must not fail the dispatcher.
            report($problem);
        }
    }

    /**
     * Everyone with a dispatch role, active or not, so that old answers stay in the conversation.
     *
     * @return array<int, string> name by user id
     */
    private static function dispatchStaff(): array
    {
        return User::query()->whereIn('role', [...Role::adminValues(), Role::Logist->value])->get(['id', 'name'])
            ->mapWithKeys(fn (User $user): array => [(int) $user->id => trim((string) $user->name) !== '' ? trim((string) $user->name).' (Dispatch)' : 'Dispatch'])->all();
    }

    /**
     * @param  list<int>  $staffIds
     * @return \Illuminate\Database\Eloquent\Builder<ChMessage>
     */
    private static function between(User $driver, array $staffIds)
    {
        return ChMessage::query()->where(fn ($either) => $either
            ->where(fn ($sent) => $sent->where('from_id', $driver->id)->whereIn('to_id', $staffIds))
            ->orWhere(fn ($received) => $received->where('to_id', $driver->id)->whereIn('from_id', $staffIds)));
    }

    /**
     * @return array{id: string, mine: bool, from: string, body: string, attachment: array{name: string, url: string}|null, sent_at: string, seen: bool}
     */
    private static function message(ChMessage $row, bool $mine, string $from): array
    {
        $file = $row->attachment ? json_decode((string) $row->attachment) : null;

        return [
            'id' => (string) $row->id,
            'mine' => $mine,
            'from' => $from,
            'body' => html_entity_decode((string) $row->body, ENT_QUOTES, 'UTF-8'),
            'attachment' => isset($file->new_name) ? [
                'name' => html_entity_decode((string) ($file->old_name ?? $file->new_name), ENT_QUOTES, 'UTF-8'),
                'url' => Chatify::getAttachmentUrl($file->new_name),
            ] : null,
            'sent_at' => ($row->created_at ?? Carbon::now())->toIso8601String(),
            // The driver's own: a dispatcher has read it. From dispatch: the driver had opened it before now.
            'seen' => (bool) $row->seen,
        ];
    }

    private static function showOnDashboard(ChMessage $message): void
    {
        try {
            $data = Chatify::parseMessage($message);
            Chatify::push('private-chatify.'.$message->to_id, 'messaging', [
                'from_id' => $message->from_id,
                'to_id' => $message->to_id,
                'message' => Chatify::messageCard($data, true),
                'data' => $data,
            ]);
        } catch (Throwable $problem) {
            // The message is saved; the dispatcher sees it when the chat is opened or reloaded.
            report($problem);
        }
    }
}
