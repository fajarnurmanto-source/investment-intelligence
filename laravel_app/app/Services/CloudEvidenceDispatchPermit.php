<?php

namespace App\Services;

use Psr\Http\Message\RequestInterface;

/** Request-local, one-shot capability; never persisted or exposed as a header.
 * Issued only by the gateway after approval, rights and budget checks.
 * No general-purpose provider exemption, retry, or billing entitlement claim. */
final class CloudEvidenceDispatchPermit
{
    private ?array $pending = null;
    private bool $consumed = false;

    public function dispatch(string $key, string $body, callable $send): mixed
    {
        if ($this->pending !== null || $key === '' || strlen($key)>512 || strlen($body)>6000) {
            throw new \RuntimeException('II_CLOUD_AI_PERMIT_SCOPE');
        }
        $this->pending = ['key'=>hash('sha256',$key),'body'=>hash('sha256',$body)];
        $this->consumed = false;
        try {
            $result = $send();
            if (!$this->consumed) throw new \RuntimeException('II_CLOUD_AI_PERMIT_UNUSED');
            return $result;
        } finally {
            $this->pending = null;
            $this->consumed = false;
        }
    }

    public function consume(RequestInterface $r): void
    {
        $p=$this->pending;
        if ($p===null || $this->consumed ||
            (string)$r->getUri()!==CloudEvidenceModelGateway::URL || $r->getMethod()!=='POST' ||
            $r->getHeaderLine('Content-Type')!=='application/json' ||
            count($r->getHeader('x-goog-api-key'))!==1 ||
            $r->hasHeader('Authorization') || $r->hasHeader('Cookie') || $r->hasHeader('Proxy-Authorization') ||
            !hash_equals($p['key'],hash('sha256',$r->getHeaderLine('x-goog-api-key'))) ||
            $r->getBody()->getSize()===null || $r->getBody()->getSize()>6000 ||
            !hash_equals($p['body'],hash('sha256',(string)$r->getBody()))) {
            throw new \RuntimeException('II_CLOUD_AI_PERMIT_DENIED');
        }
        $this->consumed=true;
    }
}
