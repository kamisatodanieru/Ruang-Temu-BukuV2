@extends('errors.layout')

@section('title', 'Sesi Formulir Berakhir')
@section('code', 'Sesi Kedaluwarsa')
@section('heading', 'Sesi Formulir Berakhir')
@section('message', 'Sesi formulir Anda telah kedaluwarsa demi keamanan. Silakan kembali, muat ulang halaman formulir, lalu kirim ulang.')

@section('actions')
    <a href="{{ url('/') }}" class="btn-primary">Kembali ke Beranda</a>
    <a href="{{ url('/login') }}" class="btn-secondary">Halaman Masuk</a>
@endsection
