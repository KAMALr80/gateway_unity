<?php

namespace App\Http\Controllers;

use App\Models\NewsletterSubscriber;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Newsletter sign-up from the storefront footer (#4): the address is stored in newsletter_subscribers, nothing else
 * happens (no email is sent). Public and rate limited; the list itself is only visible to admins.
 */
class NewsletterController extends Controller
{
    public const SUBSCRIBED_MESSAGE = "Thank you, you're subscribed.";

    public function subscribe(Request $request): JsonResponse
    {
        $request->merge(['email' => is_string($request->input('email')) ? trim($request->input('email')) : $request->input('email')]);
        $request->validate(
            ['email' => ['required', 'string', 'max:254', 'email:rfc,strict']],
            ['email.required' => 'Enter your email address.', 'email.email' => 'Enter a valid email address, like name@example.com.', 'email.max' => 'Enter a valid email address, like name@example.com.'],
        );
        $email = NewsletterSubscriber::normalize($request->input('email'));

        try {
            // One row per address. A repeat sign-up (or two at once) keeps the first row and its date. The answer is
            // the same either way, so the form does not tell anyone whether an address is already on the list.
            NewsletterSubscriber::firstOrCreate(['email' => $email], ['subscribed_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            // Another request stored the same address a moment earlier: it is on the list.
        } catch (QueryException $e) {
            Log::error('Newsletter sign-up could not be saved', ['error' => $e->getCode()]);

            return response()->json(['message' => "We couldn't save your email address just now. Please try again in a moment."], 503);
        }

        return response()->json(['message' => self::SUBSCRIBED_MESSAGE, 'status' => 'subscribed']);
    }
}
