<?php
declare(strict_types=1);

namespace App\Http;

use App\Support\MongoUriRedactor;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpException;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;

final class JsonErrorHandler
{
    public function __construct(
        private readonly ResponseFactoryInterface $factory,
        private readonly bool $showDetails,
        private readonly string $mongoUri = '',
    ) {
    }

    public function __invoke(
        ServerRequestInterface $request,
        \Throwable $e,
        bool $displayErrorDetails,
        bool $logErrors,
        bool $logErrorDetails
    ): ResponseInterface {
        [$status, $code, $message] = match (true) {
            $e instanceof ApiException => [$e->status, $e->errorCode, $e->getMessage()],
            $e instanceof HttpNotFoundException => [404, 'NOT_FOUND', 'Nie znaleziono.'],
            $e instanceof HttpMethodNotAllowedException => [405, 'METHOD_NOT_ALLOWED', 'Niedozwolona metoda.'],
            $e instanceof HttpException => [$e->getCode(), 'HTTP_ERROR', $e->getMessage()],
            default => [500, 'INTERNAL', 'Wystąpił błąd serwera.'],
        };
        $error = ['code' => $code, 'message' => $message];
        if ($status === 500) {
            error_log(MongoUriRedactor::redact((string) $e, $this->mongoUri)); // sterownik bazy cytuje w wyjątkach cały MONGO_URI
            if ($this->showDetails) {
                $error['details'] = MongoUriRedactor::redact($e->getMessage(), $this->mongoUri);
            }
        }
        return Json::write($this->factory->createResponse(), ['error' => $error], $status);
    }
}
