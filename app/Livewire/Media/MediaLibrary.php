<?php

namespace App\Livewire\Media;

use App\Models\Media;
use App\Services\MediaUploadService;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('layouts.admin')]
#[Title('Media Library')]
class MediaLibrary extends Component
{
    use WithFileUploads;

    public array $uploads = [];
    public string $viewMode = 'grid'; // grid or list
    public string $filterType = ''; // image, document, etc.
    public ?int $editingId = null;
    public string $editAltText = '';
    public bool $isEmbedMode = false; // when used as picker from PostEditor
    public array $selected = [];
    public bool $selectAll = false;

    public function updatedUploads(MediaUploadService $uploadService): void
    {
        $this->resetValidation('uploads');

        try {
            $uploadService->validateUploads($this->uploads, ['jpeg', 'jpg', 'png', 'gif', 'webp', 'avif', 'mp4', 'webm', 'pdf', 'doc', 'docx']);

            foreach ($this->uploads as $upload) {
                $uploadService->storeUploadedFile($upload, auth()->id());
            }

            $this->dispatch('notify', type: 'success', message: 'Files uploaded successfully.');
        } finally {
            $this->uploads = [];
        }
    }

    public function editMedia(int $id): void
    {
        $media = Media::findOrFail($id);
        $this->authorizeMedia($media);
        $this->editingId = $id;
        $this->editAltText = $media->alt_text ?? '';
    }

    public function updateAltText(): void
    {
        if ($this->editingId) {
            $media = Media::findOrFail($this->editingId);
            $this->authorizeMedia($media);
            $media->update(['alt_text' => $this->editAltText]);
            $this->editingId = null;
            $this->editAltText = '';
            $this->dispatch('notify', type: 'success', message: 'Alt text updated.');
        }
    }

    public function deleteMedia(int $id): void
    {
        $media = Media::findOrFail($id);
        $this->authorizeMedia($media);

        // Delete file from storage
        Storage::disk($media->disk)->delete($media->path);

        // Delete variants
        if ($media->variants) {
            foreach ($media->variants as $variantPath) {
                Storage::disk($media->disk)->delete($variantPath);
            }
        }

        $media->delete();
        $this->dispatch('notify', type: 'success', message: 'Media deleted.');
    }

    public function deleteSelected(): void
    {
        if (empty($this->selected)) {
            return;
        }

        $mediaItems = Media::whereIn('id', $this->selected)->get();

        foreach ($mediaItems as $media) {
            Storage::disk($media->disk)->delete($media->path);
            if ($media->variants) {
                foreach ($media->variants as $variantPath) {
                    Storage::disk($media->disk)->delete($variantPath);
                }
            }
            $media->delete();
        }

        $this->selected = [];
        $this->dispatch('notify', type: 'success', message: 'Selected media deleted.');
    }

    public function updatedSelectAll(bool $value): void
    {
        $this->selected = $value
            ? $this->getMediaQuery()->pluck('id')->map(fn ($id) => (string) $id)->toArray()
            : [];
    }

    /**
     * Check if the current user is authorized to modify the given media.
     */
    protected function authorizeMedia(Media $media): void
    {
        if ($media->uploaded_by !== auth()->id()
            && !auth()->user()->hasAnyRole(['super_admin', 'admin'])) {
            abort(403, 'You are not authorized to modify this media.');
        }
    }

    private function getMediaQuery()
    {
        $query = Media::orderBy('created_at', 'desc');

        if ($this->filterType === 'image') {
            $query->where('mime_type', 'like', 'image/%');
        } elseif ($this->filterType === 'document') {
            $query->where('mime_type', 'not like', 'image/%');
        }

        return $query;
    }

    public function render(): View
    {
        return view('livewire.media.media-library', [
            'mediaItems' => $this->getMediaQuery()->paginate(24),
        ]);
    }
}
