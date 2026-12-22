<?php
namespace Assistant;

/** Talks to any service with an OpenAI-style chat API: Ollama on your own server, OpenAI and others. */
final class Model
{
    private string $url;
    private string $model;
    private string $key;
    private int $timeout;

    public function __construct(string $url, string $model, string $key = '', int $timeout = 180)
    {
        $this->url = rtrim($url, '/') . '/chat/completions';
        $this->model = $model;
        $this->key = $key;
        $this->timeout = $timeout;
    }

    public function json(array $messages, array $schema): array
    {
        $headers = ['Content-Type: application/json'];
        if ($this->key !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->key;
        }
        $curl = curl_init($this->url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_POSTFIELDS => json_encode([
                'model' => $this->model,
                'messages' => $messages,
                'temperature' => 0,
                'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'plan', 'strict' => true, 'schema' => $schema]],
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if ($status === 404 || curl_errno($curl) === CURLE_COULDNT_CONNECT || curl_errno($curl) === CURLE_COULDNT_RESOLVE_HOST) {
            throw new NotReady("AI model not ready (HTTP $status) " . curl_error($curl));
        }
        if ($body === false || $status !== 200) {
            throw new \RuntimeException("AI model request failed (HTTP $status) " . curl_error($curl));
        }
        $text = json_decode($body, true)['choices'][0]['message']['content'] ?? '';
        $plan = json_decode($text, true);
        if (!is_array($plan)) {
            throw new PlanError('I could not understand that question. Try wording it another way.');
        }
        return $plan;
    }
}
