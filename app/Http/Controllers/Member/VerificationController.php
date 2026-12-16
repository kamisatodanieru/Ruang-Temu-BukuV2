<?php

namespace App\Http\Controllers\Member;

use App\Http\Controllers\Controller;
use App\Services\MemberVerificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class VerificationController extends Controller
{
    public function show(Request $request, MemberVerificationService $verificationService): View
    {
        $member = $request->user()->loadMissing(['role', 'verificationRejector:id,name']);

        return view('member.verification.show', [
            'member' => $member,
            'maxAttempts' => $verificationService->maxUploadAttempts(),
        ]);
    }

    public function upload(Request $request, MemberVerificationService $verificationService): RedirectResponse
    {
        $request->validate([
            'ktm_photo' => [
                'required',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:2048',
                'dimensions:min_width=200,min_height=120,max_width=6000,max_height=6000',
            ],
        ], [
            'ktm_photo.required' => 'Foto KTM wajib dipilih.',
            'ktm_photo.file' => 'Berkas foto KTM tidak valid.',
            'ktm_photo.image' => 'Berkas yang diunggah harus berupa gambar.',
            'ktm_photo.mimes' => 'Format foto KTM hanya boleh JPG, JPEG, PNG, atau WEBP.',
            'ktm_photo.max' => 'Ukuran foto KTM maksimal 2 MB.',
            'ktm_photo.dimensions' => 'Resolusi foto KTM minimal 200x120 piksel dan maksimal 6000x6000 piksel.',
        ]);

        $verificationService->uploadKtmPhoto(
            member: $request->user(),
            file: $request->file('ktm_photo'),
            request: $request,
        );

        return redirect()
            ->route('member.verification.show')
            ->with('success', 'Foto KTM berhasil diunggah dan sedang menunggu verifikasi Petugas.');
    }
}
