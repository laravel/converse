<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Create your GitHub App</title>
</head>
<body>
    <form method="post" action="{{ $action }}">
        <input type="hidden" name="manifest" value="{{ $manifest }}">
        <noscript><button type="submit">Continue to GitHub</button></noscript>
    </form>
    <script>document.forms[0].submit()</script>
</body>
</html>
