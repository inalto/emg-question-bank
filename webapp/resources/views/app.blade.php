<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ config('app.name') }} — exam question bank</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
</head>
<body>
<a class="skip" href="#main" data-act="skip">Skip to content</a>
<header class="top">
    <div class="wrap top-in">
        <a class="brand" href="#/">
            <span class="brand-mark" aria-hidden="true">EMG</span>
            <span class="brand-text">EndoMet &amp; Gastro <small>exam question bank</small></span>
        </a>
        <nav aria-label="Main">
            <a href="#/" data-nav="dashboard">Dashboard</a>
            <a href="#/train" data-nav="train">Train</a>
            <a href="#/exam" data-nav="exam">Exam simulation</a>
            <a href="#/browse" data-nav="browse">Question bank</a>
            <a href="#/data" data-nav="data">Progress &amp; data</a>
        </nav>
    </div>
</header>
<main id="main" class="wrap" tabindex="-1">
    <p class="loading">Loading the question bank…</p>
</main>
<footer class="wrap foot">
    <span id="foot-bank"></span>
    <span>Progress is stored only in this browser. Answers are student-marked and AI-reviewed, not official keys.</span>
</footer>
<div id="modal" class="modal" hidden></div>
<noscript><p class="wrap">This application needs JavaScript.</p></noscript>
<script src="{{ asset('js/shuffle.js') }}?v={{ filemtime(public_path('js/shuffle.js')) }}"></script>
<script src="{{ asset('js/progress.js') }}?v={{ filemtime(public_path('js/progress.js')) }}"></script>
<script src="{{ asset('js/app.js') }}?v={{ filemtime(public_path('js/app.js')) }}"></script>
</body>
</html>
