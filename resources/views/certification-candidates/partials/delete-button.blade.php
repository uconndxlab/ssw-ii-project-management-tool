<button type="submit" form="{{ $formId }}" class="dropdown-item text-danger"
        data-confirm
        data-confirm-title="Delete candidate?"
        data-confirm-record="{{ $candidate->name }}"
        data-confirm-message="This permanently deletes the candidate and everything below. It can’t be undone."
        data-confirm-details-url="{{ route('certification-candidates.delete-impact', $candidate) }}"
        data-confirm-type="{{ $candidate->name }}"
        data-confirm-action="Delete candidate"><i class="bi bi-trash me-2" aria-hidden="true"></i>Delete candidate</button>
