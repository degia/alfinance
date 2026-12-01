<?php

namespace App\Http\Requests;

use App\Http\Controllers\Concerns\AuthorizesWorkspaceData;
use App\Models\Workspace;
use App\Support\Workspace\ActiveWorkspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi pembuatan sesi rekonsiliasi baru.
 *
 * Otorisasi ditangani controller lewat {@see AuthorizesWorkspaceData}; di sini
 * cukup memastikan user sudah login.
 */
class ReconciliationRequest extends FormRequest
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
            'account_id' => [
                'required',
                // Akun yang diarsipkan sengaja tidak ikut: tidak ada rekening
                // koran baru untuk akun yang sudah ditutup.
                Rule::exists('accounts', 'id')
                    ->where('workspace_id', $workspaceId)
                    ->whereNull('archived_at'),
            ],
            // Rekening koran selalu bertanggal masa lalu atau hari ini —
            // saldo akhir bulan depan belum ada yang bisa dicocokkan.
            'statement_date' => ['required', 'date', 'before_or_equal:today'],
            'statement_balance' => ['required', 'decimal:0,2', 'max:9999999999999.99', 'min:-9999999999999.99'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'account_id.required' => __('Akun yang direkonsiliasi wajib dipilih.'),
            'account_id.exists' => __('Akun tidak ditemukan atau sudah diarsipkan.'),
            'statement_date.required' => __('Tanggal rekening koran wajib diisi.'),
            'statement_date.before_or_equal' => __('Tanggal rekening koran tidak boleh di masa depan.'),
            'statement_balance.required' => __('Saldo akhir menurut bank wajib diisi.'),
            'statement_balance.decimal' => __('Saldo akhir harus berupa angka dengan maksimal 2 desimal.'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'account_id' => __('akun'),
            'statement_date' => __('tanggal rekening koran'),
            'statement_balance' => __('saldo akhir menurut bank'),
            'notes' => __('catatan'),
        ];
    }

    public function accountId(): int
    {
        return (int) $this->validated('account_id');
    }

    public function statementDate(): string
    {
        return (string) $this->validated('statement_date');
    }

    public function statementBalance(): string
    {
        return (string) $this->validated('statement_balance');
    }

    public function notes(): ?string
    {
        $value = trim((string) $this->validated('notes'));

        return $value === '' ? null : $value;
    }

    private function workspaceId(): int
    {
        $workspace = ActiveWorkspace::workspace();

        abort_if(! $workspace instanceof Workspace, 403);

        return $workspace->id;
    }
}
