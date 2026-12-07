<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\CaptchaService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CaptchaController extends Controller
{
    /**
     * Bangkitkan dan kirimkan gambar PNG CAPTCHA untuk form autentikasi publik.
     */
    public function image(Request $request, string $context, CaptchaService $captchaService): Response
    {
        if (! in_array($context, CaptchaService::ALLOWED_CONTEXTS, true)) {
            abort(404);
        }

        $token = $request->query('token');
        $code = $captchaService->generate($request, $context, is_string($token) ? $token : null);
        $pngBinary = $captchaService->renderPng($code);

        return response($pngBinary, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }
}
