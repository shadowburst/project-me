<?php

namespace App\Actions\Access;

use Carbon\CarbonInterval;
use Illuminate\Support\Facades\Mail;

/**
 * Send a sign-in link to any address. The account is created when the link is used,
 * so the response never tells whether the address is known.
 */
class RequestSignInLink
{
    public function __construct(private IssueSignInLink $issue) {}

    public function handle(string $email): void
    {
        $email = IssueSignInLink::normalize($email);
        $url = $this->issue->handle($email, null, CarbonInterval::minutes(15));

        Mail::to($email)->send(new SignInLinkMail($url));
    }
}
