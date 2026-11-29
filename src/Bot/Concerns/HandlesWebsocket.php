<?php

declare(strict_types=1);

namespace LaraGram\Server\Bot\Concerns;

use LaraGram\Server\Http\Query;
use LaraGram\Server\Updates\UpdateType;
use LaraGram\Server\Websocket\Request;
use LaraGram\Server\Websocket\Subscription;

/**
 * subscribeWebsocket, unsubscribeWebsocket and getWebsocketInfo: updates
 * pushed over a WebSocket connection, a third way next to getUpdates and
 * webhooks, which exclude each other as webhooks and getUpdates do.
 *
 * @mixin \LaraGram\Server\Bot\Client
 */
trait HandlesWebsocket
{
    private ?Subscription $subscription = null;

    private int $lastSubscriptionCloseDate = 0;

    private int $lastSubscriptionCloseCode = 0;

    private string $lastSubscriptionCloseReason = '';

    /** close or logOut was called, so a subscription is closed normally rather than with an error. */
    private bool $closedByRequest = false;

    public function processSubscribeWebsocketQuery(Query $query): void
    {
        if ($query->websocket === null) {
            $query->fail(400, 'Bad Request: subscribeWebsocket requires a WebSocket connection');

            return;
        }
        if ($this->hasActiveWebhook()) {
            $query->fail(409, 'Conflict: can\'t use subscribeWebsocket method while webhook is active; use deleteWebhook to delete the webhook first');

            return;
        }

        $this->abortLongPollWith('Conflict: terminated by subscription');
        $this->updateAllowedUpdateTypes($query);
        if (self::boolArg($query, 'drop_pending_updates')) {
            $this->tqueue?->clear(0);
        }

        // the newest subscription wins, as the newest getUpdates request does
        $previous = $this->subscription;
        $this->subscription = null;
        $previous?->closeWithError(409, 'Conflict: terminated by other subscription');

        $ip = $query->getPeerIpAddress();
        $this->subscription = new Subscription(
            $query->websocket,
            $this->tqueue,
            fn (Request $request): Query => $this->sendSubscriptionRequest($request, $ip),
            function (Subscription $subscription, int $code, string $reason): void {
                $this->lastSubscriptionCloseDate = $this->getUnixTime();
                $this->lastSubscriptionCloseCode = $code;
                $this->lastSubscriptionCloseReason = $reason;
                if ($this->subscription === $subscription) {
                    $this->subscription = null;
                }
            },
            $this->parameters->tempDirectory,
            $this->parameters->fileStorage ? null : fn () => $this->mtproto(),
            $this->parameters->logger,
        );
        $query->answerQuery(true);
    }

    public function processUnsubscribeWebsocketQuery(Query $query): void
    {
        if (self::boolArg($query, 'drop_pending_updates')) {
            $this->tqueue?->clear(0);
        }

        $subscription = $this->subscription;
        if ($subscription === null) {
            $query->answerQuery(true, 'Subscription is not active');

            return;
        }

        // the requests still running, this one included when sent over the subscription, are answered first
        $this->subscription = null;
        $subscription->finish();
        $query->answerQuery(true, 'Subscription was closed');
    }

    public function processGetWebsocketInfoQuery(Query $query): void
    {
        $subscription = $this->subscription;
        $object = [
            'is_active' => $subscription !== null,
            'pending_update_count' => $this->tqueue?->size() ?? 0,
        ];
        if ($subscription !== null) {
            $object['ip_address'] = $subscription->remoteAddress();
            $object['start_date'] = $subscription->startDate();
            if ($this->allowedUpdateTypes !== UpdateType::DEFAULT_ALLOWED) {
                $types = [];
                for ($i = 0; $i < UpdateType::SIZE; $i++) {
                    if ((($this->allowedUpdateTypes >> $i) & 1) !== 0) {
                        $types[] = UpdateType::NAMES[$i];
                    }
                }
                $object['allowed_updates'] = $types;
            }
            $object['active_request_count'] = $subscription->activeRequestCount();
        }
        if ($this->lastSubscriptionCloseDate > 0) {
            $object['last_close_date'] = $this->lastSubscriptionCloseDate;
            $object['last_close_code'] = $this->lastSubscriptionCloseCode;
            if ($this->lastSubscriptionCloseReason !== '') {
                $object['last_close_reason'] = $this->lastSubscriptionCloseReason;
            }
        }

        $query->answerQuery($object);
    }

    /**
     * The conflict of a getUpdates or setWebhook request while subscribed.
     */
    private function failSubscriptionConflict(Query $query): bool
    {
        if ($this->subscription === null) {
            return false;
        }

        $method = $query->method() === 'getupdates' ? 'getUpdates' : 'setWebhook';
        $query->fail(409, "Conflict: can't use {$method} method while a subscription is active; use unsubscribeWebsocket first");

        return true;
    }

    /**
     * A request the bot sent over its subscription, handled as the same
     * request over HTTP.
     */
    private function sendSubscriptionRequest(Request $request, string $ip): Query
    {
        $query = new Query($this->botToken, $this->isTestDc, $request->method, $request->args,
            [['content-type', $request->files === [] ? 'application/json' : 'multipart/form-data']], $request->files, $ip);
        $this->send($query);

        return $query;
    }

    /**
     * The bot is closing: its subscription ends normally after close or
     * logOut, and with the closing error otherwise (a restart, for one).
     */
    private function closeSubscription(): void
    {
        $subscription = $this->subscription;
        if ($subscription === null) {
            return;
        }

        $this->subscription = null;
        if ($this->closedByRequest) {
            $subscription->finish();
        } else {
            [$code, $message] = $this->getClosingError();
            // the bot stops: nothing waits for the client's answer
            $subscription->closeWithError($code, $message, true);
        }
    }
}
