{{-- To a PLKS renewal's contractor, that its passports are ready (App\Mail\PassportsReady): the message as staff wrote
     it, plain like any email, each list's names and passport nos. in columns --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $email->subject }}</title>
</head>
<body style="margin: 0; padding: 16px; font-family: Arial, Helvetica, sans-serif; font-size: 14px; line-height: 1.5; color: #1f2937;">
    @foreach ($blocks as $block)
        @if ($block['table'])
            <table cellpadding="0" cellspacing="0" style="border-collapse: collapse; font-family: Arial, Helvetica, sans-serif; font-size: 14px; line-height: 1.5; color: #1f2937;">
                @foreach ($block['lines'] as $line)
                    <tr>
                        @foreach (explode("\t", $line) as $cell)
                            <td style="padding: 0 24px 0 0; vertical-align: top;">{{ $cell }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </table>
        @else
            <div>{!! collect($block['lines'])->map(fn (string $line) => e($line))->implode("<br>\n") !!}</div>
        @endif
    @endforeach
</body>
</html>
