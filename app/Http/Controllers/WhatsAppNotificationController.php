<?php

namespace App\Http\Controllers;

use App\Models\MembershipNotification;
use App\Services\WhatsAppService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WhatsAppNotificationController extends Controller
{
    /**
     * Todos los recordatorios por WhatsApp del gimnasio, con filtros y un resumen por estado.
     * La fecha que se filtra es la de creación del registro: los fallidos no tienen sent_at.
     */
    public function index(Request $request)
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['sent', 'failed', 'pending'])],
            'type' => ['nullable', Rule::in([WhatsAppService::TYPE_EXPIRING_SOON, WhatsAppService::TYPE_EXPIRES_TODAY])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $query = MembershipNotification::query()
            ->where('gimnasio_id', $request->user()->gimnasio_id)
            ->where('channel', WhatsAppService::CHANNEL)
            ->when($filters['type'] ?? null, fn (Builder $q, $type) => $q->where('type', $type))
            ->when($filters['from'] ?? null, fn (Builder $q, $from) => $q->whereDate('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $q, $to) => $q->whereDate('created_at', '<=', $to))
            ->when($filters['search'] ?? null, function (Builder $q, $search) {
                $like = '%' . trim($search) . '%';
                $q->whereHas('member', fn (Builder $m) => $m
                    ->where('name', 'like', $like)
                    ->orWhere('identification', 'like', $like)
                    ->orWhere('phone', 'like', $like));
            });

        // Resumen con los mismos filtros salvo el de estado, para que los contadores no se vacíen al filtrar.
        $summary = (clone $query)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $notifications = $query
            ->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->with(['member:id,name,identification,phone', 'membership:id,end_date'])
            ->latest('created_at')
            ->latest('id')
            ->paginate(50, ['id', 'member_id', 'membership_id', 'type', 'status', 'error_message', 'sent_at', 'created_at', 'updated_at']);

        // Sin los atributos calculados del miembro (is_expired consulta las membresías de cada cliente).
        $notifications->getCollection()->each(fn ($n) => $n->member?->setAppends([]));

        return response()->json(array_merge($notifications->toArray(), [
            'summary' => [
                'sent' => (int) ($summary['sent'] ?? 0),
                'failed' => (int) ($summary['failed'] ?? 0),
                'pending' => (int) ($summary['pending'] ?? 0),
            ],
        ]));
    }
}
