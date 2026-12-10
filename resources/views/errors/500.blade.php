@extends('errors.layout')

@section('title', 'Terjadi Gangguan Sistem')
@section('code', '500')
@section('heading', 'Terjadi Gangguan Sistem')
@section('message', 'Sistem mengalami kendala saat memproses permintaan Anda. Silakan coba kembali beberapa saat lagi.')

@section('actions')
    <a href="{{ url('/') }}" class="btn-primary">Kembali ke Beranda</a>
@endsection
