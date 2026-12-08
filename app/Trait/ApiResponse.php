<?php

declare(strict_types=1);

namespace App\Trait;

use Illuminate\Http\JsonResponse;

final class ApiResponse
{
    /**
     * Send a successful JSON response.
     *
     * @param string|null $msg
     * @param array|null|object  $data
     * @param bool        $status
     * @param int         $code
     *
     * @return JsonResponse
     */
    public static function sendResponse($msg = null, $data = null, $status = true, $code = 200)
    {
        $response = [
            'status' => $status,
            'message' => $msg,
            'data' => $data,
        ];

        return response()->json($response, $code);
    }

    /**
     * Send an error JSON response.
     *
     * @param string $msg
     * @param int $status
     */
    public static function errorResponse($msg,$status=403): JsonResponse
    {
        $response = [
            'status' => false,
            'message' => $msg,
        ];

        return response()->json($response, $status);
    }
}
