<?php
/**
 * Helper untuk mengirim response JSON secara konsisten dari seluruh API.
 */
function jsonResponse($data, int $code = 200): void
{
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
