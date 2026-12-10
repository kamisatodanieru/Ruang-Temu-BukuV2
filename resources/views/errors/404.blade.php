@extends('errors.layout')

@section('title', 'Halaman Tidak Ditemukan')
@section('code', '404')
@section('heading', 'Halaman Tidak Ditemukan')
@section('message', 'Halaman atau data yang Anda cari tidak tersedia atau telah dipindahkan.')

@section('actions')
    <a href="{{ url('/catalog') }}" class="btn-primary">Jelajahi Katalog Buku</a>
    <a href="{{ url('/') }}" class="btn-secondary">Kembali ke Beranda</a>
@endsection
