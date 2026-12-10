@extends('errors.layout')

@section('title', 'Layanan Dalam Pemeliharaan')
@section('code', '503')
@section('heading', 'Layanan Sedang Dalam Pemeliharaan')
@section('message', 'Perpustakaan digital sedang menjalani pemeliharaan singkat. Silakan kunjungi kembali beberapa saat lagi.')

@section('actions')
    <a href="{{ url('/') }}" class="btn-primary">Muat Ulang</a>
@endsection
