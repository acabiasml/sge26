<form data-shared method="post" onsubmit="return false">
    @csrf
    <input type="hidden" name="confirm_batch" value="1">
    @if($school->usesPhysicalRegistry())
        <input type="hidden" name="issuance_token" value="{{ (string) Illuminate\Support\Str::uuid() }}">
        <div class="tc-grid">
            <label>Livro físico<input class="form-control" name="registry_book" maxlength="50" required></label>
            <label>Responsável pelo registro<input class="form-control" name="registered_by" maxlength="150" required></label>
        </div>
    @else
        @include('credential-registry.book-choice', ['requiresBook' => true, 'citeDocumentRegulation' => false])
    @endif
    @if($kind === 'history')
        @if($school->usesPhysicalRegistry())
            <label>Data de registro<input name="registration_date" class="form-control" type="date" value="{{ $today }}" max="{{ $today }}" required></label>
        @endif
        <label>Forma de assinatura
            <select name="signature_mode" class="form-control" required>
                <option value="digital">Digital · assinar externamente com ICP-Brasil</option>
                <option value="physical">Física · imprimir, carimbar e assinar</option>
            </select>
        </label>
    @else
        <div class="tc-grid">
            <label>Local de emissão<input name="issued_place" class="form-control" value="{{ collect([$school->district, $school->city.'-'.$school->state])->filter()->join(', ') }}" required maxlength="150"></label>
            <label>Data de emissão<input name="issued_date" class="form-control" type="date" max="{{ $today }}" value="{{ $today }}" required></label>
            <label>Data de registro<input name="registration_date" class="form-control" type="date" value="{{ $today }}" max="{{ $today }}" required></label>
            <label>Ato autorizativo da turma (PDF)<input type="file" name="authorization_pdf" class="form-control-file" accept="application/pdf" required></label>
            @if($today > $course->technicalProgram->authorization_ends_at?->toDateString())
                <label>Continuidade dos estudos (PDF)<input type="file" name="continuation_proof" class="form-control-file" accept="application/pdf"></label>
            @endif
        </div>
        <label class="d-block mt-2"><input type="checkbox" name="evidence_reviewed" value="1" required> Conferi os comprovantes de cada estudante e o ato desta oferta.</label>
    @endif
</form>
