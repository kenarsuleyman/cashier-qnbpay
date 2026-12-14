<?php

namespace CashierQnbpay\Api\Responses;

/**
 * A decoded QNBpay response: {"status_code": 100, "status_description": "...", "data": ...}.
 *
 * The newer endpoints answer validation errors with HTTP 400 and
 * {"title": "One or more validation errors occurred.", "errors": {"field": ["..."]}}.
 */
class QnbpayResponse
{
    public const SUCCESS = 100;

    final public function __construct(
        protected array $data,
        public readonly int $httpStatus = 200,
    ) {
    }

    public function statusCode(): int
    {
        return (int) ($this->data['status_code'] ?? 0);
    }

    public function ok(): bool
    {
        return $this->statusCode() === self::SUCCESS;
    }

    public function description(): ?string
    {
        $description = $this->data['status_description'] ?? $this->data['message'] ?? $this->data['title'] ?? null;

        if (is_array($this->data['errors'] ?? null) && $this->data['errors'] !== []) {
            $fields = [];

            foreach ($this->data['errors'] as $field => $messages) {
                $fields[] = ltrim((string) $field, '$.').': '.implode(' ', (array) $messages);
            }

            $description = trim(($description ?? '').' '.implode('; ', $fields));
        }

        return $description;
    }

    /** A validation error of the newer endpoints (HTTP 400 with an "errors" object). */
    public function validationFailed(): bool
    {
        return $this->httpStatus === 400 && isset($this->data['errors']);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return data_get($this->data, $key, $default);
    }

    /** The "data" object of payment responses. */
    public function payload(): array
    {
        return is_array($this->data['data'] ?? null) ? $this->data['data'] : [];
    }

    public function toArray(): array
    {
        return $this->data;
    }

    public static function from(QnbpayResponse $response): static
    {
        return new static($response->data, $response->httpStatus);
    }
}
