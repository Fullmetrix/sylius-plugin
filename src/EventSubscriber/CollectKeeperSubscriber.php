<?php

declare(strict_types=1);

namespace Fullmetrix\SyliusPlugin\EventSubscriber;

use Fullmetrix\SyliusPlugin\Service\CollectRunner;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class CollectKeeperSubscriber implements EventSubscriberInterface
{
    /** @var \Closure(): bool */
    private \Closure $finisher;

    public function __construct(
        private readonly CollectRunner $runner,
        ?\Closure $finisher = null,
    ) {
        $this->finisher = $finisher ?? static function (): bool {
            if (\function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();

                return true;
            }
            if (\function_exists('litespeed_finish_request')) {
                @litespeed_finish_request();

                return true;
            }

            return false;
        };
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::TERMINATE => ['onTerminate', -64],
        ];
    }

    public function onTerminate(TerminateEvent $event): void
    {
        if (!\is_array($event->getRequest()->attributes->get(KeeperSubscriber::REQUEST_ATTRIBUTE)) || 204 !== $event->getResponse()->getStatusCode()) {
            return;
        }

        try {
            if (!($this->finisher)() || !$this->runner->isDue()) {
                return;
            }
            if (\PHP_SESSION_ACTIVE === session_status()) {
                session_write_close();
            }
            ignore_user_abort(true);
            if (\function_exists('set_time_limit')) {
                @set_time_limit(90);
            }
            $this->runner->runFromBrowser();
        } catch (\Throwable) {
        }
    }
}
