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

    public function dispatch(string $key, string $body, callable $send, string $provider = CloudEvidenceModelGateway::PROVIDER): mixed
    {
        if ($this->pending !== null || $key === '' || strlen($key)>512 || strlen($body)>6000) {
            throw new \RuntimeException('II_CLOUD_AI_PERMIT_SCOPE');
        }
        $profile=CloudEvidenceProviders::get($provider);
        $this->pending = ['key'=>hash('sha256',$profile['prefix'].$key),'body'=>hash('sha256',$body),'profile'=>$profile];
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
            (string)$r->getUri()!==$p['profile']['url'] || $r->getMethod()!=='POST' ||
            $r->getHeaderLine('Content-Type')!=='application/json' ||
            count($r->getHeader($p['profile']['header']))!==1 ||
            ($p['profile']['header']==='Authorization'?$r->hasHeader('x-goog-api-key'):$r->hasHeader('Authorization')) || $r->hasHeader('Cookie') || $r->hasHeader('Proxy-Authorization') ||
            !hash_equals($p['key'],hash('sha256',$r->getHeaderLine($p['profile']['header']))) ||
            $r->getBody()->getSize()===null || $r->getBody()->getSize()>6000 ||
            !hash_equals($p['body'],hash('sha256',(string)$r->getBody()))) {
            throw new \RuntimeException('II_CLOUD_AI_PERMIT_DENIED');
        }
        $this->consumed=true;
    }
}
