<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

final class ApiResponse
{
    public function __construct(private readonly ResponseFactory $responseFactory)
    {
    }

    /**
     * @param  array<string, mixed>|JsonResource  $data
     * @param  array<string, string>  $headers
     */
    public function success(
        array|JsonResource $data,
        array $headers = [],
        ?int $status = null,
        ?string $message = null,
    ): JsonResponse {
        $response = $data instanceof JsonResource
            ? $data->response()
            : $this->responseFactory->json(['data' => $data]);

        if ($status !== null) {
            $response->setStatusCode($status);
        }

        $httpStatus = $response->getStatusCode();
        $envelope = [
            'status' => $httpStatus,
            'message' => $message ?? HttpResponse::$statusTexts[$httpStatus] ?? 'Success',
        ] + (array) $response->getData();

        return $response->setData($envelope)->withHeaders($headers);
    }

    public function problem(HttpResponse $response): JsonResponse
    {
        $status = $response->getStatusCode();
        $title = HttpResponse::$statusTexts[$status] ?? 'Request Failed';
        $original = $response->isClientError() && $response instanceof JsonResponse
            ? $response->getData(true)
            : [];
        $message = $original['message'] ?? null;
        $defaultDetail = $status === HttpResponse::HTTP_INTERNAL_SERVER_ERROR ? 'Server Error' : $title;
        $detail = is_string($message) && trim($message) !== '' ? $message : $defaultDetail;

        $data = [
            'type' => 'about:blank',
            'title' => $title,
            'status' => $status,
            'detail' => $detail,
            'message' => $detail,
        ];

        if (is_array($original['errors'] ?? null)) {
            $data['errors'] = $original['errors'];
        }

        $problem = $this->responseFactory->json($data, $status);
        $problem->headers = clone $response->headers;
        $problem->headers->set('Content-Type', 'application/problem+json');
        $problem->headers->remove('Content-Length');

        return $problem;
    }

    public function noContent(): Response
    {
        return $this->responseFactory->noContent();
    }
}
