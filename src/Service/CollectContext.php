<?php

declare(strict_types=1);

namespace Fullmetrix\SyliusPlugin\Service;

use Doctrine\Persistence\ObjectRepository;
use Sylius\Component\Channel\Model\ChannelInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RequestContextAwareInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class CollectContext
{
    public const PATH = '/fullmetrix/api/stream';

    private const URL_PATTERN = '#^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/.*)?$#';

    private const HOST_PATTERN = '/^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?(:[0-9]{1,5})?$/';

    public function __construct(
        private readonly ConfigStore $config,
        private readonly RequestStack $requests,
        private readonly RequestContextAwareInterface $router,
        private readonly ?ObjectRepository $channels = null,
        private readonly ?TokenStorageInterface $tokens = null,
    ) {
    }

    public function siteUrl(): ?string
    {
        $stored = $this->config->get(ConfigStore::KEY_SITE_URL);
        if (\is_string($stored) && 1 === preg_match(self::URL_PATTERN, $stored)) {
            return $stored;
        }
        if (null === $this->channels) {
            return null;
        }

        try {
            foreach ($this->channels->findAll() as $channel) {
                if (!$channel instanceof ChannelInterface || !$channel->isEnabled()) {
                    continue;
                }
                $hostname = $channel->getHostname();
                if (\is_string($hostname) && 1 === preg_match(self::HOST_PATTERN, $hostname)) {
                    return 'https://' . strtolower($hostname);
                }
            }
        } catch (\Throwable) {
        }

        return null;
    }

    public function rememberSiteUrl(Request $request): void
    {
        $stored = $this->config->get(ConfigStore::KEY_SITE_URL);
        if ((\is_string($stored) && '' !== $stored) || !$this->config->isRegistered()) {
            return;
        }
        $url = $request->getSchemeAndHttpHost();
        if (1 === preg_match(self::URL_PATTERN, $url)) {
            $this->config->set(ConfigStore::KEY_SITE_URL, $url);
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function within(string $siteUrl, callable $work): mixed
    {
        $request = Request::create(rtrim($siteUrl, '/') . self::PATH, 'GET');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $token = $this->tokens?->getToken();
        $this->tokens?->setToken(null);
        $saved = [];
        while (null !== ($previous = $this->requests->pop())) {
            $saved[] = $previous;
        }
        $context = $this->router->getContext();
        $backup = clone $context;
        $this->requests->push($request);
        $context->fromRequest($request);

        try {
            return $work();
        } finally {
            while (null !== $this->requests->pop()) {
            }
            foreach (array_reverse($saved) as $previous) {
                $this->requests->push($previous);
            }
            self::restore($context, $backup);
            $this->tokens?->setToken($token);
        }
    }

    private static function restore(RequestContext $context, RequestContext $backup): void
    {
        $context->setBaseUrl($backup->getBaseUrl());
        $context->setPathInfo($backup->getPathInfo());
        $context->setMethod($backup->getMethod());
        $context->setHost($backup->getHost());
        $context->setScheme($backup->getScheme());
        $context->setHttpPort($backup->getHttpPort());
        $context->setHttpsPort($backup->getHttpsPort());
        $context->setQueryString($backup->getQueryString());
        $context->setParameters($backup->getParameters());
    }
}
