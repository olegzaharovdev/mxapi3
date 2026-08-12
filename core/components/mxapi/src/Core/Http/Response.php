<?php

namespace MxApi\Core\Http;

/**
 * Ответ API.
 *
 * Конверт успеха:  {"success": true, "meta": {...}, "data": ...}
 * Конверт ошибки:  {"success": false, "error": {"code": ..., "message": ..., "details": {...}}}
 *
 * Тело может быть массивом либо генератором строк (см. stream()): выгрузка на
 * десятки мегабайт отдаётся по строке, а не собирается в памяти целиком.
 */
class Response
{
    /** @var int */
    private $status;

    /** @var array */
    private $headers;

    /** @var array|null */
    private $payload;

    /** @var callable|null Печатает тело сам; используется для потоковой отдачи. */
    private $streamer;

    private function __construct($status, array $headers = [])
    {
        $this->status = $status;
        $this->headers = $headers;
    }

    /**
     * @param mixed $data
     * @param array $meta
     * @param int $status
     * @return self
     */
    public static function success($data = null, array $meta = [], $status = 200)
    {
        $response = new self($status);
        $payload = ['success' => true];
        if (!empty($meta)) {
            $payload['meta'] = $meta;
        }
        $payload['data'] = $data;
        $response->payload = $payload;

        return $response;
    }

    /**
     * @param string $code
     * @param string $message
     * @param int $status
     * @param array $details
     * @return self
     */
    public static function error($code, $message, $status = 400, array $details = [])
    {
        $response = new self($status);
        $response->payload = [
            'success' => false,
            'error' => [
                'code' => $code,
                'message' => $message,
                'details' => $details,
            ],
        ];

        return $response;
    }

    /**
     * @param ApiException $exception
     * @return self
     */
    public static function fromException(ApiException $exception)
    {
        return self::error(
            $exception->getErrorCode(),
            $exception->getMessage(),
            $exception->getStatus(),
            $exception->getDetails()
        );
    }

    /**
     * 304: данные не изменились, клиент оставляет свою копию. Тела нет.
     *
     * @param string $etag Значение ETag, по которому совпало.
     * @return self
     */
    public static function notModified($etag = '')
    {
        $response = new self(304);
        if ($etag !== '') {
            $response->headers['ETag'] = $etag;
        }

        return $response;
    }

    /**
     * Версия тела ответа для условного GET.
     *
     * Кавычки проставляем сами: эндпоинту достаточно отдать хэш, а голое
     * значение без кавычек — невалидный ETag, и прокси его молча выбросит.
     *
     * @param string $value
     * @param bool $weak Слабый валидатор (W/): тело может отличаться байтами,
     *                   но семантически это те же данные.
     * @return self
     */
    public function withEtag($value, $weak = false)
    {
        $value = trim((string)$value);
        if ($value === '') {
            return $this;
        }

        if (strpos($value, '"') !== 0 && stripos($value, 'W/"') !== 0) {
            $value = '"' . $value . '"';
        }

        if ($weak && stripos($value, 'W/') !== 0) {
            $value = 'W/' . $value;
        }

        return $this->withHeader('ETag', $value);
    }

    /**
     * Потоковый ответ: колбэк сам печатает тело.
     *
     * @param callable $streamer
     * @param int $status
     * @return self
     */
    public static function stream(callable $streamer, $status = 200)
    {
        $response = new self($status);
        $response->streamer = $streamer;

        return $response;
    }

    /**
     * @param string $name
     * @param string $value
     * @return self
     */
    public function withHeader($name, $value)
    {
        $clone = clone $this;
        $clone->headers[$name] = $value;

        return $clone;
    }

    /**
     * @return int
     */
    public function getStatus()
    {
        return $this->status;
    }

    /**
     * @return array
     */
    public function getHeaders()
    {
        return $this->headers;
    }

    /**
     * @param string $name Имена заголовков регистронезависимы.
     * @return bool
     */
    public function hasHeader($name)
    {
        foreach (array_keys($this->headers) as $header) {
            if (strcasecmp($header, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array|null Тело для не-потокового ответа; для потокового — null.
     */
    public function getPayload()
    {
        return $this->payload;
    }

    /**
     * @return bool
     */
    public function isStream()
    {
        return $this->streamer !== null;
    }

    /**
     * Отправляет ответ клиенту. Единственное место, где ядро пишет в вывод.
     *
     * @return void
     */
    public function send()
    {
        // 204 и 304 по RFC 9110 тела не имеют: json_encode(null) отдал бы
        // строку "null", и клиент принял бы её за содержимое.
        $hasBody = $this->status !== 204 && $this->status !== 304;

        if (!headers_sent()) {
            http_response_code($this->status);
            if ($hasBody) {
                header('Content-Type: application/json; charset=utf-8');
            }
            // Только по умолчанию: эндпоинт, отдающий ETag, вправе разрешить
            // клиенту хранить копию — иначе no-store обесценивает условный GET.
            if (!$this->hasHeader('Cache-Control')) {
                header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            }
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }

        if (!$hasBody) {
            return;
        }

        if ($this->streamer !== null) {
            call_user_func($this->streamer);

            return;
        }

        echo json_encode($this->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
