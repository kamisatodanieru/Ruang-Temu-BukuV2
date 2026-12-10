@extends('errors.layout')

@section('title', 'Terlalu Banyak Permintaan')
@section('code', '429')
@section('heading', 'Terlalu Banyak Permintaan')
@section('message', 'Aktivitas permintaan melebihi batas sementara. Mohon tunggu beberapa saat sebelum mencoba kembali.')

@section('actions')
    <a href="{{ url('/catalog') }}" class="btn-primary">Kembali ke Katalog</a>
@endsection
