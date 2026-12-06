<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>{{ $judul }}</title>
</head>

<body style="font-family: Arial, sans-serif; background: #f8f6f2; padding: 24px;">

    <div style="max-width: 600px; margin: auto; padding: 32px; background: #ffffff; border-radius: 12px;">

        <h2 style="color: #b8752e;">
            WeCare
        </h2>

        <h3 style="color: #493b32;">
            {{ $judul }}
        </h3>

        @foreach ($pesan as $baris)
            <p style="font-size: 14px; color: #555555; line-height: 1.7;">
                {{ $baris }}
            </p>
        @endforeach

        <hr style="border: none; border-top: 1px solid #eeeeee; margin: 24px 0;">

        <p style="font-size: 13px; color: #888888;">
            Email ini dikirim secara otomatis oleh WeCare.
        </p>

        <p style="font-size: 13px; color: #888888;">
            Salam,<br>
            Tim WeCare
        </p>

    </div>

</body>

</html>
