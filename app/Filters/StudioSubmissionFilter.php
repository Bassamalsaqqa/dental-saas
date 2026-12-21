<?php

declare(strict_types=1);

namespace App\Filters;

use App\Libraries\StudioContext;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/** First-party clinic forms only. Authentication, tenant and route permissions run first. */
final class StudioSubmissionFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (!StudioContext::matchesSubmission($request)) {
            if ($request->isAJAX() || str_contains($request->getHeaderLine('Accept'), 'application/json')) {
                return service('response')->setStatusCode(403)->setJSON([
                    'error'=>['code'=>'tenant_context_changed', 'message'=>lang('Studio.contextChanged')],
                ]);
            }

            // Do not redirect to an old record or attach the rejected clinic's data to the next view.
            return redirect()->to(session('is_impersonating') ? 'dashboard' : 'clinic/select', 303)
                ->with('error', lang('Studio.submissionChanged'));
        }

        // Keep command allowlists, audit data and idempotency payloads unchanged.
        $post = $request->getPost();
        if (array_key_exists('rendered_context', $post)) {
            unset($post['rendered_context']);
            $request->setGlobal('post', $post);
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}
