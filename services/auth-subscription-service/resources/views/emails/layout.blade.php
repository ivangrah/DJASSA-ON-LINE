<!DOCTYPE html>
<html lang="fr" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>@yield('titre', 'Djassa Online')</title>
</head>
<body style="margin:0;padding:0;background-color:#F6F6F6;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#F6F6F6;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:520px;background-color:#FFFFFF;border-radius:12px;overflow:hidden;">
                    <tr>
                        <td style="background-color:#780000;padding:20px 32px;">
                            <span style="font-family:Arial,Helvetica,sans-serif;font-size:22px;font-weight:bold;color:#FFFFFF;letter-spacing:-0.5px;">Djassa Online</span>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:32px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5;color:#121212;">
                            @yield('contenu')
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:20px 32px;background-color:#121212;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.5;color:#FFFFFF;">
                            Djassa Online — marketplace d’occasion et de troc à Abidjan.<br>
                            Cet e-mail est automatique : ne répondez pas.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
