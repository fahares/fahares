<?php

namespace App\Http\Controllers;

use App\Models\Post;
use App\Support\Locales;
use Illuminate\Http\Request;

class PostController extends Controller
{
    public function index(Request $request)
    {
        $this->abortUnlessShown($request);
        $posts = Post::published()->inLocale()->orderByDesc('published_at')->orderByDesc('id')->paginate(20);

        return view('posts.index', compact('posts'));
    }

    public function show(Request $request, $id)
    {
        $this->abortUnlessShown($request);
        $post = Post::find((int) $id);
        // A draft is visible only to those who manage posts, for preview
        abort_unless($post && ($post->isPublished() || $request->user()?->can('posts.manage')), 404);

        // Each language has its own posts (step 14.634): a post of another language is at its own language's address
        if ($post->locale !== app()->getLocale()) {
            $canSee = Locales::isPublic($post->locale)
                || (isset(Locales::active()[$post->locale]) && $request->user()?->can('posts.manage'));
            abort_unless($canSee, 404);

            return redirect(Locales::route($post->locale, 'posts.show', ['id' => $post->getRouteKey()] + $request->query()), 301);
        }

        $canonicalKey = $post->getRouteKey();
        if ($id !== $canonicalKey && urldecode($id) !== $canonicalKey) {
            return redirect()->route('posts.show', array_merge(['id' => $canonicalKey], $request->query()), 301);
        }

        // The language switch and hreflang: the linked version of this post in each language, else that language's list
        $manager = (bool) $request->user()?->can('posts.manage');
        $alternates = [];
        foreach (array_keys(Locales::active()) as $code) {
            $linked = $post->translationIn($code);
            $alternates[$code] = $linked && ($linked->isPublished() || $manager)
                ? Locales::route($code, 'posts.show', $linked)
                : Locales::route($code, 'posts.index');
        }
        view()->share('localeAlternates', $alternates);

        return view('posts.show', compact('post'));
    }

    /** While the Jarideh is off (config app.posts_public, step 14.411), only those who manage posts see its pages. */
    private function abortUnlessShown(Request $request): void
    {
        abort_unless(config('app.posts_public') || $request->user()?->can('posts.manage'), 404);
    }
}
