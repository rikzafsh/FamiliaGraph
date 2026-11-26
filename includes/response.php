<?php
/**
 * Helper untuk mengirim response JSON secara konsisten dari seluruh API.
 *
 * Mode uji (tools/selftest.php mendefinisikan FG_SELFTEST): response tidak mengakhiri skrip,
 * melainkan dilempar sebagai ApiResponse agar bisa ditangkap dan diperiksa oleh pengujinya.
 */
class ApiResponse extends Exception
{
    public $payload;
    public $status;

    public function __construct($payload, int $status)
    {
        parent::__construct('api-response');
        $this->payload = $payload;
        $this->status  = $status;
    }
}

function jsonResponse($data, int $code = 200): void
{
    if (defined('FG_SELFTEST')) {
        throw new ApiResponse($data, $code);
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

/** Kirim response gagal dengan pesan yang ramah dibaca. */
function fail(string $message, int $code = 422, array $extra = []): void
{
    jsonResponse(array_merge(['success' => false, 'message' => $message], $extra), $code);
}
