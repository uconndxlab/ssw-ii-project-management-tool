@extends('layouts.app')

@section('title', 'Login')

@section('content')
<div class="app-auth">
    <div class="app-auth-panel">
        <div class="card">
            <div class="card-body">
                <div class="app-auth-brand">
                    <span class="app-rail-mark app-auth-mark" aria-hidden="true">II</span>
                    <h1 class="app-auth-title">{{ config('app.name') }}</h1>
                </div>

                {{-- session.js shows this when this browser was signed in before. --}}
                @unless(session('logged_out'))
                    <div class="alert alert-info" role="status" data-signed-out hidden>You were signed out. Sign in to continue.</div>
                @endunless

                @if(session('error'))
                    <div class="alert alert-danger">{{ session('error') }}</div>
                @endif

                @if(session('status'))
                    <div class="alert alert-success">{{ session('status') }}</div>
                @endif

                @if ($errors->any())
                    <div class="alert alert-danger">
                        <ul class="mb-0">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form method="POST" action="{{ route('login') }}" data-return="{{ session('url.intended', route('dashboard')) }}" data-last-user="{{ request()->cookie('last_user') }}">
                    @csrf

                    <div class="mb-3">
                        <label for="email" class="form-label">Email</label>
                        <input type="email" 
                               class="form-control @error('email') is-invalid @enderror" 
                               id="email" 
                               name="email" 
                               value="{{ old('email') }}" 
                               autocomplete="username"
                               required 
                               autofocus>
                        @error('email')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-3">
                        <label for="password" class="form-label">Password</label>
                        <input type="password" 
                               class="form-control @error('password') is-invalid @enderror" 
                               id="password" 
                               name="password" 
                               autocomplete="current-password"
                               required>
                        @error('password')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-3 @if(filled(config('mail.from.address'))) d-flex justify-content-between align-items-center @endif">
                        <div class="form-check mb-0">
                            <input type="checkbox" class="form-check-input" id="remember" name="remember">
                            <label class="form-check-label" for="remember">Remember me</label>
                        </div>
                        @if(filled(config('mail.from.address')))
                            <a href="{{ route('password.request') }}" class="btn btn-link btn-sm px-0 text-decoration-none">
                                Forgot password?
                            </a>
                        @endif
                    </div>

                    <button type="submit" class="btn btn-primary w-100">Login</button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
