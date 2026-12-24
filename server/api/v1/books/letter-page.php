<?php

/**
 * Draws one letter for the game.
 *
 * POST /api/v1/books/letter-page with {"title", "text"} answers
 * {"type": "book.letter_page", "width", "height", "png"}: the size the book
 * menu shows the page at, and the picture as base64. The title is only logged;
 * the game shows it in its own lists. 422 means the text cannot be drawn and
 * asking again gives the same answer, so the game shows the plain text.
 * No database is opened and nothing is stored.
 */
declare(strict_types=1);

use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\BookManager\LetterPage;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $body = RequestBody::read();
    // JSON may write each byte of the text as six characters.
    if ($body === false || strlen($body) > 6 * (LetterPage::MAX_TEXT_BYTES + LetterPage::MAX_TITLE_BYTES) + 100) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = json_decode($body, true, 3, JSON_THROW_ON_ERROR);
    $title = is_array($input) ? ($input['title'] ?? null) : null;
    $text = is_array($input) ? ($input['text'] ?? null) : null;
    if (!is_string($title) || strlen($title) > LetterPage::MAX_TITLE_BYTES || !is_string($text)) {
        throw new InvalidArgumentException('title and text must be strings within their limits.');
    }
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
    return;
}

try {
    $png = LetterPage::draw($text);
    sendJsonResponse(200, [
        'type' => 'book.letter_page',
        'width' => LetterPage::WIDTH,
        'height' => LetterPage::HEIGHT,
        'png' => base64_encode($png),
    ]);
} catch (InvalidArgumentException $exception) {
    sendJsonResponse(422, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'LetterPageApi', "Letter \"{$title}\" was not drawn: {$exception->getMessage()}");
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
