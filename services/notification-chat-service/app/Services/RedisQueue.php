<?php
namespace App\Services;
use Illuminate\Support\Facades\Log;
/**
 * File de jobs asynchrone Redis (RESP LPUSH / BRPOPLPUSH) sans extension ni dépendance.
 *
 * Fiabilité : BRPOPLPUSH déplace le job atomiquement de la file vers une liste
 * « processing ». Il n'est retiré de processing (LREM = ACK) qu'après traitement :
 * si le worker meurt entre le pop et l'ACK, le job sera requeue au démarrage
 * suivant (requeueProcessing) puis retraité, jamais perdu.
 */
class RedisQueue
{
    private readonly string $processing;

    public function __construct(private readonly string $host, private readonly int $port, private readonly string $queue)
    {
        $this->processing = $queue.':processing';
    }

    public function push(string $type, array $payload): bool
    {
        $value = json_encode(['type'=>$type,'payload'=>$payload,'queued_at'=>now()->toIso8601String()], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

        return $this->pushRaw((string) $value);
    }

    /** Injection brute d'une valeur (rejeu / tests) : pop() la valide avant traitement. */
    public function pushRaw(string $value): bool
    {
        return $this->command(['LPUSH', $this->queue, $value]) !== null;
    }

    /**
     * Pop fiable : file -> processing en une commande atomique.
     * Un payload JSON invalide est ACK immédiatement (jamais de poison éternel) et ignoré.
     */
    public function pop(int $timeout = 1): ?QueueJob
    {
        $raw = $this->command(['BRPOPLPUSH', $this->queue, $this->processing, (string) $timeout]);
        if (! is_string($raw)) return null;
        $data = json_decode($raw, true);
        if (! is_array($data)) {
            $this->ackRaw($raw);
            Log::warning('[Queue] payload JSON invalide : job acquitté sans traitement');
            return null;
        }

        return new QueueJob($raw, $data);
    }

    /** ACK : retire le job traité de la liste processing. */
    public function ack(QueueJob $job): void
    {
        $this->ackRaw($job->raw);
    }

    private function ackRaw(string $raw): void
    {
        $this->command(['LREM', $this->processing, '1', $raw]);
    }

    /**
     * Requeue des jobs restés en processing (worker mort avant ACK).
     * À appeler au démarrage du worker : suppose un seul worker par file.
     */
    public function requeueProcessing(): int
    {
        $count = 0;
        while (is_string($this->command(['RPOPLPUSH', $this->processing, $this->queue]))) {
            $count++;
        }

        return $count;
    }

    protected function command(array $args): mixed
    {
        $socket = @fsockopen($this->host,$this->port,$errno,$errstr,0.3);
        if (! $socket) { Log::debug('[Queue] Redis indisponible'); return null; }
        try {
            fwrite($socket, $this->encode($args));
            return $this->read($socket);
        } catch (\Throwable $e) { Log::debug('[Queue] erreur', ['error'=>$e->getMessage()]); return null; }
        finally { fclose($socket); }
    }
    private function encode(array $args): string
    {
        $out='*'.count($args)."\r\n";
        foreach($args as $a){$out.='$'.strlen((string)$a)."\r\n".(string)$a."\r\n";}
        return $out;
    }
    private function read($socket,int $depth=0): mixed
    {
        $line=fgets($socket);
        if($line===false||$line===''||$depth>8)return null;
        $line=rtrim($line,"\r\n"); $t=$line[0]??''; $r=substr($line,1);
        if($t==='+')return $r;
        if($t==='-')return null;
        if($t===':')return (int)$r;
        if($t==='$'){ $n=(int)$r; if($n<0)return null; $d=''; while(strlen($d)<$n){$c=fread($socket,$n-strlen($d)); if(!$c)break; $d.=$c;} fread($socket,2); return $d; }
        if($t==='*'){ $n=(int)$r; if($n<0)return null; $a=[]; for($i=0;$i<$n;$i++)$a[]=$this->read($socket,$depth+1); return $a; }
        return $line;
    }
}
