<div style="font-family:Arial,Helvetica,sans-serif;max-width:560px;margin:0 auto;background:#F6F6F6;padding:24px 12px">
  <div style="background:#FFFFFF;border-radius:12px;overflow:hidden">
    <div style="background:#780000;padding:20px 24px">
      <span style="font-size:20px;font-weight:bold;color:#FFFFFF;letter-spacing:-0.5px">Djassa Online</span>
    </div>
    <div style="padding:24px;color:#121212;font-size:16px;line-height:1.5">
      <h2 style="font-size:18px;margin:0 0 16px;color:#121212">{{ $titre }}</h2>
      <p style="margin:0 0 16px">{{ $intro }}</p>
      <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 16px;font-size:15px">
        <tr>
          <td style="padding:4px 12px 4px 0;color:#555555">Lieu</td>
          <td style="padding:4px 0"><strong>{{ $lieu }}</strong></td>
        </tr>
        <tr>
          <td style="padding:4px 12px 4px 0;color:#555555">Date</td>
          <td style="padding:4px 0"><strong>{{ $date }}</strong></td>
        </tr>
        @if(! empty($motif))
        <tr>
          <td style="padding:4px 12px 4px 0;color:#555555">Motif</td>
          <td style="padding:4px 0"><strong>{{ $motif }}</strong></td>
        </tr>
        @endif
      </table>
      @if(! empty($avertissement))
        <p style="margin:0 0 16px;padding:12px;background:#F6F6F6;border-left:4px solid #780000;color:#121212">{{ $avertissement }}</p>
      @endif
      <p style="margin:0;color:#555555;font-size:14px">Merci d’utiliser Djassa Online.</p>
    </div>
    <div style="padding:16px 24px;background:#121212;color:#FFFFFF;font-size:12px;line-height:1.5">
      Djassa Online — marketplace d’occasion et de troc à Abidjan.<br>
      Cet e-mail est automatique : ne répondez pas.
    </div>
  </div>
</div>
