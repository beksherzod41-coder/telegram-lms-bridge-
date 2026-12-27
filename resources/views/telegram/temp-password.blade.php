@extends('layouts.app')
@section('title', __('Vaqtinchalik parol'))

@section('content')
<h1>{{ __('Vaqtinchalik parol') }}</h1>
<div class="card stack" style="max-width:560px">
    <div><b>{{ $target->full_name }}</b> · {{ $target->role->label() }}</div>
    <div>{{ __('Login') }}: <code>{{ $target->username }}</code></div>
    <div>{{ __('Vaqtinchalik parol') }}: <code style="font-size:20px">{{ $password }}</code></div>
    <div class="note warn">{{ __('Bu sahifa faqat bir marta ochiladi. Parolni foydalanuvchiga shaxsan bering va kirgandan keyin almashtirishini soʻrang.') }}</div>
    <div><a class="btn secondary" href="{{ route('admin.users.edit', $target) }}">{{ __('Foydalanuvchi sahifasi') }}</a></div>
</div>
@endsection
