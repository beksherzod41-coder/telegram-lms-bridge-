@extends(auth()->user()->role === \App\Enums\Role::Student ? 'layouts.student' : 'layouts.app')
@section('title', __('Telegram bot'))

@section('content')
<h1>{{ __('Telegram bot') }}</h1>

<div class="card stack" style="max-width:640px">
    @include('telegram._status')
</div>
@endsection
