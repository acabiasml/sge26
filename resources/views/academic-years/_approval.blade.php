@php($uploadErrors = collect($errors->get('approval_documents.*'))->flatten()->merge($errors->get('approval_documents'))->unique())
<h3 class="h6">{{ __('Homologação do ano letivo') }}</h3>
@if ($academicYear->approvalDocuments->isNotEmpty())
    <ul class="mb-3 pl-3">
        @foreach ($academicYear->approvalDocuments as $document)
            <li>
                <a href="{{ route('academic-years.approval-documents.download', [$academicYear, $document->id]) }}">
                    <i class="fas fa-file-pdf mr-1" aria-hidden="true"></i>{{ $document->name }}
                </a>
            </li>
        @endforeach
    </ul>
@elseif ($academicYear->approved_at)
    <p class="text-muted">{{ __('Nenhum PDF de comprovação arquivado para esta homologação.') }}</p>
@endif

<form method="POST" enctype="multipart/form-data" action="{{ route('academic-years.approve', $academicYear) }}">
    @csrf @method('PATCH')
    @unless ($academicYear->approved_at)
        <div class="form-group">
            <label for="approved_at">{{ __('Data da homologação') }}</label>
            <input id="approved_at" name="approved_at" type="date" value="{{ old('approved_at') }}" class="form-control @error('approved_at') is-invalid @enderror" required>
        </div>
    @endunless
    @error('approved_at') <div class="text-danger mb-2">{{ $message }}</div> @enderror

    <div class="form-group">
        <label for="approval_documents">{{ __('PDFs de comprovação') }}</label>
        <input id="approval_documents" name="approval_documents[]" type="file" accept=".pdf,application/pdf" class="form-control-file"
            aria-describedby="approval-documents-help{{ $uploadErrors->isNotEmpty() ? ' approval-documents-errors' : '' }}"
            @if ($uploadErrors->isNotEmpty()) aria-invalid="true" @endif multiple required>
        <small id="approval-documents-help" class="form-text text-muted">{{ __('Selecione um ou mais PDFs de até 20 MB cada.') }}</small>
        @if ($uploadErrors->isNotEmpty())
            <div id="approval-documents-errors" class="text-danger">
                @foreach ($uploadErrors as $message)
                    <div>{{ $message }}</div>
                @endforeach
            </div>
        @endif
    </div>
    <button class="btn btn-primary" type="submit">
        <i class="fas fa-file-upload mr-1" aria-hidden="true"></i>
        {{ $academicYear->approved_at ? __('Anexar comprovantes') : __('Registrar homologação') }}
    </button>
</form>
