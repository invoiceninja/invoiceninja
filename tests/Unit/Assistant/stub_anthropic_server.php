<?php

/**
 * A stand-in for Anthropic's streaming endpoint, run with `php -S` by
 * AnthropicResponseTest. The path picks the behaviour:
 *
 *  /stream/v1/messages  three events: one at once, one a second later, and
 *                       one after two silent seconds
 *  /busy/v1/messages    a 529 refusal
 *  /echo/v1/messages    the request headers and body, as JSON
 */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if (str_starts_with($path, '/busy/')) {
    http_response_code(529);
    header('Content-Type: application/json');
    header('request-id: req_busy');
    echo '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}';

    return;
}

if (str_starts_with($path, '/echo/')) {
    header('Content-Type: application/json');
    echo json_encode(['headers' => getallheaders(), 'body' => file_get_contents('php://input')]);

    return;
}

header('Content-Type: text/event-stream');
header('request-id: req_stream');

while (ob_get_level() > 0) {
    ob_end_flush();
}

$event = fn (string $type) => "event: {$type}\ndata: {\"type\":\"{$type}\"}\n\n";

echo $event('message_start');
flush();
sleep(1);
echo $event('content_block_start');
flush();
sleep(2);
echo $event('message_stop');
flush();
