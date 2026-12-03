<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\MarketingPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class MarketingPageController extends Controller
{
    /**
     * Display the marketing pages admin panel.
     */
    public function index(): Response
    {
        $pages = MarketingPage::orderBy('created_at', 'desc')->get();

        return Inertia::render('Marketing', [
            'pages' => $pages,
            'successMessage' => session('success'),
        ]);
    }

    /**
     * Store a newly created marketing page in storage.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'active' => 'boolean',
        ]);

        // Clean SEO-friendly slug generation with Spanish character support
        $slug = Str::slug($validated['title']);
        
        // Ensure slug uniqueness
        $originalSlug = $slug;
        $counter = 1;
        while (MarketingPage::where('slug', $slug)->exists()) {
            $slug = $originalSlug . '-' . $counter;
            $counter++;
        }

        $page = MarketingPage::create([
            'title' => $validated['title'],
            'slug' => $slug,
            'content' => $validated['content'],
            'active' => $validated['active'] ?? true,
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'MARKETING_PAGE_CREATE',
            'description' => "Se creó la página de marketing: {$page->title} con slug: {$page->slug}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Página de marketing creada correctamente.');
    }

    /**
     * Update the specified marketing page in storage.
     */
    public function update(Request $request, $id): RedirectResponse
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'active' => 'boolean',
            'slug' => 'required|string|max:255',
        ]);

        $page = MarketingPage::findOrFail($id);

        // Clean slug formatting
        $slug = Str::slug($validated['slug']);
        
        // Check uniqueness if the slug is changing
        if ($slug !== $page->slug) {
            $originalSlug = $slug;
            $counter = 1;
            while (MarketingPage::where('slug', $slug)->where('id', '!=', $id)->exists()) {
                $slug = $originalSlug . '-' . $counter;
                $counter++;
            }
            $page->slug = $slug;
        }

        $page->title = $validated['title'];
        $page->content = $validated['content'];
        $page->active = $validated['active'] ?? true;
        $page->save();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'MARKETING_PAGE_UPDATE',
            'description' => "Se actualizó la página de marketing: {$page->title}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Página de marketing actualizada correctamente.');
    }

    /**
     * Remove the specified marketing page from storage.
     */
    public function destroy(Request $request, $id): RedirectResponse
    {
        $page = MarketingPage::findOrFail($id);
        $title = $page->title;
        $page->delete();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'MARKETING_PAGE_DELETE',
            'description' => "Se eliminó la página de marketing: {$title}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Página de marketing eliminada correctamente.');
    }

    /**
     * Display the public campaign page for patients.
     */
    public function showPublic(string $slug): Response
    {
        $page = MarketingPage::where('slug', $slug)->where('active', true)->firstOrFail();

        return Inertia::render('MarketingPublic', [
            'page' => $page,
        ]);
    }
}
