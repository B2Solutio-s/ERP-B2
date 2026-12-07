<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Intercambio de regalos · B2</title>
</head>
<body style="margin:0;padding:0;background:#f2f4f3;font-family:Arial,Helvetica,sans-serif;color:#172341;">
    @php($imagen = $message->embedData($imagenInvitacion, 'invitacion-intercambio.jpeg', 'image/jpeg'))
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f2f4f3;">
        <tr><td align="center" style="padding:20px 10px;">
            <table role="presentation" width="640" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:640px;background:#ffffff;">
                <tr><td style="padding:0;line-height:0;font-size:0;">
                    <a href="{{ $enlace }}" target="_blank" style="display:block;border:0;text-decoration:none;">
                        <img src="{{ $imagen }}" width="640" alt="Invitación al intercambio de regalos de B2 para {{ $primerNombre }}. Selecciona la imagen para registrar tus opciones." style="display:block;width:100%;max-width:640px;height:auto;border:0;">
                    </a>
                </td></tr>
                <tr><td align="center" style="padding:14px 18px 20px;font-size:13px;line-height:1.4;color:#4b5363;">
                    Si la imagen no aparece, <a href="{{ $enlace }}" style="color:#07583b;font-weight:bold;">abre aquí el intercambio de regalos</a>.
                </td></tr>
            </table>
        </td></tr>
    </table>
</body>
</html>
