<?php

namespace App\Http\Requests;

use App\Models\Workspace;
use App\Support\Workspace\ActiveWorkspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi centang/lepas transaksi di lembar kerja rekonsiliasi.
 *
 * Satu request untuk satu baris maupun "centang semua": frontend selalu
 * mengirim array id, jadi tidak ada dua endpoint yang aturannya bisa berbeda.
 *
 * Kelayakan tiap id (milik akun yang benar, belum diklaim sesi lain, masih di
 * dalam tanggal rekening koran) sengaja TIDAK divalidasi di sini — itu urusan
 * `ReconciliationService` yang memfilternya dengan query yang sama dengan
 * lembar kerjanya. Di sini cukup memastikan id-nya ada di workspace ini.
 */
class ReconciliationLineRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $workspaceId = $this->workspaceId();

        return [
            'transaction_ids' => ['required', 'array', 'min:1', 'max:500'],
            'transaction_ids.*' => [
                'integer',
                Rule::exists('transactions', 'id')->where('workspace_id', $workspaceId),
            ],
            'matched' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'transaction_ids.required' => __('Pilih minimal satu transaksi.'),
            'transaction_ids.max' => __('Maksimal 500 transaksi sekali centang.'),
            'transaction_ids.*.exists' => __('Transaksi tidak ditemukan di workspace ini.'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'transaction_ids' => __('transaksi'),
            'matched' => __('status cocok'),
        ];
    }

    /**
     * @return array<int, int>
     */
    public function transactionIds(): array
    {
        /** @var array<int, mixed> $ids */
        $ids = $this->validated('transaction_ids');

        return array_values(array_map(static fn (mixed $id): int => (int) $id, $ids));
    }

    public function matched(): bool
    {
        return $this->boolean('matched');
    }

    private function workspaceId(): int
    {
        $workspace = ActiveWorkspace::workspace();

        abort_if(! $workspace instanceof Workspace, 403);

        return $workspace->id;
    }
}
