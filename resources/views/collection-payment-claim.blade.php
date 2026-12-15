<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Assign payment</title>
    <style>
        body { font: 1rem/1.5 system-ui, sans-serif; color: #0f172a; background: #f8fafc; margin: 0; }
        main { max-width: 28rem; margin: 3rem auto; padding: 1.5rem; background: white; border-radius: 1rem; }
        label, input, button { display: block; }
        input, button { font: inherit; padding: .6rem .8rem; border-radius: .5rem; margin-top: .5rem; }
        input { box-sizing: border-box; width: 100%; border: 1px solid #64748b; }
        button { margin-top: 1rem; color: white; background: #155e75; border: 0; }
    </style>
</head>
<body>
    <main>
        <h1>{{ $title }}</h1>
        <p>Payment confirmed · ₱{{ $amount }}</p>
        @if ($assigned)
            <p>The name for this payment has been recorded.</p>
        @else
            <form method="post" action="{{ $action }}">
                @csrf
                <label for="participant_name">Who is this payment for?</label>
                <input id="participant_name" name="participant_name" maxlength="120" required value="{{ old('participant_name') }}" autocomplete="off">
                @error('participant_name')
                    <p role="alert">{{ $message }}</p>
                @enderror
                <button type="submit">Save name</button>
            </form>
        @endif
    </main>
</body>
</html>
