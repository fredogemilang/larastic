<?php

namespace App\Livewire\Media;

use App\Models\Media;
use App\Services\MediaUploadService;
use Illuminate\View\View;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class MediaPicker extends Component
{
    use WithFileUploads, WithPagination;

    public bool $showModal = false;
    public string $targetField = '';
    public array $uploads = [];
    public string $search = '';
    public string $activeTab = 'library';

    #[On('open-media-picker')]
    public function openPicker(string $targetField = ''): void
    {
        $this->targetField = $targetField;
        $this->showModal = true;
        $this->search = '';
        $this->activeTab = 'library';
        $this->uploads = [];
        $this->resetValidation();
        $this->resetPage();
    }

    public function closePicker(): void
    {
        $this->showModal = false;
        $this->targetField = '';
        $this->uploads = [];
        $this->resetValidation();
    }

    public function updatedUploads(MediaUploadService $uploadService): void
    {
        $this->resetValidation('uploads');

        try {
            $uploadService->validateUploads($this->uploads, ['jpeg', 'jpg', 'png', 'gif', 'webp', 'avif', 'mp4', 'webm']);

            foreach ($this->uploads as $upload) {
                $uploadService->storeUploadedFile($upload, auth()->id());
            }

            $this->activeTab = 'library';
        } finally {
            $this->uploads = [];
        }
    }

    public function selectImage(int $id): void
    {
        $media = Media::findOrFail($id);
        $this->dispatch('media-selected', url: $media->url, field: $this->targetField, id: $media->id);
        $this->closePicker();
    }

    public function render(): View
    {
        $query = Media::where(function($q) {
            $q->where('mime_type', 'like', 'image/%')
              ->orWhere('mime_type', 'like', 'video/%');
        })->orderBy('created_at', 'desc');

        if ($this->search) {
            $search = str_replace(['%', '_'], ['\%', '\_'], $this->search);
            $query->where('filename', 'like', '%' . $search . '%');
        }

        return view('livewire.media.media-picker', [
            'mediaItems' => $query->paginate(24),
        ]);
    }
}
