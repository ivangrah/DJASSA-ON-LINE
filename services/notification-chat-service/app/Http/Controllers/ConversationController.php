<?php
namespace App\Http\Controllers;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
class ConversationController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $id=(string)$request->header('X-User-Id');
        abort_unless($id!=='',401,'Identité manquante.');
        $data=$request->validate([
            'participant_2'=>['required','uuid'],
            'article_id'=>['nullable','uuid'],
            'offre_troc_id'=>['nullable','uuid'],
        ]);
        abort_if($data['participant_2']===$id,422,'Impossible de converser avec soi-même.');
        $other=$data['participant_2'];
        $articleId=$data['article_id']??null;
        $query=Conversation::query()->where(function ($pair) use ($id,$other) {
            $pair->where(function ($order) use ($id,$other) {
                $order->where('participant_1',$id)->where('participant_2',$other);
            })->orWhere(function ($order) use ($id,$other) {
                $order->where('participant_1',$other)->where('participant_2',$id);
            });
        });
        if ($articleId===null) {
            $query->whereNull('article_id');
        } else {
            $query->where('article_id',$articleId);
        }
        $conversation=$query->first();
        if ($conversation===null) {
            $participants=[$id,$other];
            sort($participants,SORT_STRING);
            $conversation=Conversation::firstOrCreate([
                'participant_1'=>$participants[0],'participant_2'=>$participants[1],'article_id'=>$articleId,
            ], ['offre_troc_id'=>$data['offre_troc_id']??null,'dernier_message_at'=>now()]);
        }
        return response()->json($conversation->toArray(),201);
    }
}
