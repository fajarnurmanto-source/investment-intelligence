<?php
namespace App\Services;

/** Reviewed fixed provider/model catalogue, never user-controlled URLs or
 * arbitrary model routing. Review deadlines fail closed. */
final class CloudEvidenceProviders
{
    public const GROQ='groq_ai';
    public const GROQ_URL='https://api.groq.com/openai/v1/chat/completions';
    public const GROQ_MODEL='openai/gpt-oss-20b';
    public static function all():array {
        return [
            CloudEvidenceModelGateway::PROVIDER=>['name'=>'Google Gemini','model'=>CloudEvidenceModelGateway::MODEL,'url'=>CloudEvidenceModelGateway::URL,
                'header'=>'x-goog-api-key','prefix'=>'','cache_namespace'=>'gemini','review_until'=>'2027-01-02',
                'key_url'=>'https://aistudio.google.com/api-keys','terms_url'=>'https://ai.google.dev/gemini-api/docs/pricing'],
            self::GROQ=>['name'=>'Groq · GPT-OSS','model'=>self::GROQ_MODEL,'url'=>self::GROQ_URL,
                'header'=>'Authorization','prefix'=>'Bearer ','cache_namespace'=>'groq','review_until'=>'2027-01-02',
                'key_url'=>'https://console.groq.com/keys','terms_url'=>'https://console.groq.com/docs/billing-faqs'],
        ];
    }
    public static function get(string $provider):array {
        return self::all()[$provider]??throw new \InvalidArgumentException('II_CLOUD_AI_PROVIDER_UNSUPPORTED');
    }
    public static function isEndpoint(string $url):bool {
        return in_array($url,array_column(self::all(),'url'),true);
    }
}
