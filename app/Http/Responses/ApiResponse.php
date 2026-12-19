<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;

final class ApiResponse
{
    public function __construct(private readonly ResponseFactory $responseFactory)
    {
    }

    /**
     * @param  array<string, mixed>|JsonResource  $data
     * @param  array<string, string>  $headers
     */
    public function success(array|JsonResource $data, array $headers = []): JsonResponse
    {
        $response = $data instanceof JsonResource
            ? $data->response()
            : $this->responseFactory->json(['data' => $data]);

        return $response->withHeaders($headers);
    }

    public function noContent(): Response
    {
        return $this->responseFactory->noContent();
    }
}
