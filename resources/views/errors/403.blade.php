@extends('errors.layout')

@section('title', 'Akses Ditolak')
@section('code', '403')
@section('heading', 'Akses Ditolak')
@section('message', 'Anda tidak memiliki izin untuk mengakses halaman atau menjalankan tindakan ini.')

@section('actions')
    <a href="{{ url('/') }}" class="btn-primary">Kembali ke Beranda</a>
    <a href="{{ url('/catalog') }}" class="btn-secondary">Lihat Katalog</a>
@endsection
