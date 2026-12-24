<?php

namespace App\Http\Controllers;

use App\Domain\Lists\Invitations\ListLinks;
use App\Domain\Lists\ListViewer;
use App\Models\ListLink;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** The page a list link opens, for someone with an account here and someone without. */
final class JoinController extends Controller
{
    public const CODE = '[A-Za-z0-9-]{6,40}';

    /** The code in the URL must not leak onward. */
    private const PRIVATE_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'none',
    ];

    public function __construct(private readonly ListLinks $links) {}

    public function show(Request $request, string $code): Response|RedirectResponse
    {
        $link = $this->links->find($code);
        $user = $request->user();
        if ($link !== null && $user instanceof User) {
            // They may have used it already, while signing up at the provider.
            if (! ListLinks::works($link)) {
                $this->links->claimFor($user);
            }
            if (ListViewer::for($user, $link->list)->isMember()) {
                return redirect()->route('lists.show', $link->list_id)->withHeaders(self::PRIVATE_HEADERS);
            }
        }

        return $this->page($code, $link !== null && ListLinks::works($link) ? $link : null);
    }

    public function store(string $code, #[CurrentUser] User $user): Response|RedirectResponse
    {
        $link = $this->links->find($code);
        if ($link === null) {
            return $this->page($code, null);
        }
        try {
            $this->links->join($user, $link);
        } catch (HttpException $refused) {
            // Used, but perhaps by them, when their sign-in could not ask the provider.
            if ($refused->getStatusCode() !== 410 || $this->links->claimFor($user) === 0 || ! ListViewer::for($user, $link->list)->isMember()) {
                return $this->page($code, $refused->getStatusCode() === 410 ? null : $link, $refused);
            }
        }

        return redirect()->route('lists.show', $link->list_id)->withHeaders(self::PRIVATE_HEADERS);
    }

    private function page(string $code, ?ListLink $link, ?HttpException $problem = null): Response
    {
        return response()->view('join', [
            'code' => $code,
            'link' => $link,
            'problem' => $problem?->getMessage(),
        ], $problem?->getStatusCode() ?? ($link === null ? 404 : 200), self::PRIVATE_HEADERS);
    }
}
