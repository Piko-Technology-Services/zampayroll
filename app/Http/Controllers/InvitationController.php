<?php

namespace App\Http\Controllers;

use App\Http\Requests\CompleteInvitationRequest;
use App\Http\Requests\InviteUserRequest;
use App\Mail\InvitationMail;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class InvitationController extends Controller
{
    /**
     * Company admin invites a new team member by email.
     */
    public function store(InviteUserRequest $request)
    {
        Log::info('InvitationController@store executed');

        $inviter = $request->user();
        $company = $inviter->company;

        Log::info('InvitationController@store executed', [
            'inviter_id' => $inviter->id,
            'company_id' => optional($company)->id,
            'email' => $request->input('email'),
        ]);

        abort_unless($company, 404);

        [$invitation, $rawToken] = DB::transaction(function () use ($company, $inviter, $request) {
            return Invitation::issue(
                $company,
                $inviter,
                $request->input('email'),
                $request->input('role'),
                $request->input('position')
            );
        });

        Mail::to($invitation->email)->send(new InvitationMail($invitation, $rawToken, $company));

        return back()->with('success', "An invitation has been sent to {$invitation->email}.");
    }

    /**
     * Company admin revokes a pending invitation.
     */
    public function revoke(Request $request, Invitation $invitation)
    {
        $user = $request->user();

        // Company data isolation: an admin may only revoke invitations belonging to their own company.
        abort_unless($user->belongsToCompany($invitation->company_id), 403);

        $invitation->update(['status' => 'revoked']);

        return back()->with('success', 'The invitation has been revoked.');
    }

    /**
     * GET /invitations/{token}/accept
     * Public entry point clicked from the invitation email. The token is a
     * random, single-use, expiring secret — no company id or invitation id is exposed.
     */
    public function accept(string $token)
    {
        $invitation = Invitation::findValidByRawToken($token);

        if (! $invitation) {
            return view('invitations.accept', [
                'invalid' => true,
                'token' => $token,
            ]);
        }

        $existingUser = User::where('email', $invitation->email)->first();

        // If the visitor is already logged in under a different account, don't silently
        // merge company access onto whoever happens to be signed in on this browser.
        if (Auth::check() && Auth::user()->email !== $invitation->email) {
            return view('invitations.accept', [
                'invalid' => false,
                'wrongAccount' => true,
                'invitation' => $invitation,
                'token' => $token,
            ]);
        }

        // A user belongs to one company. Don't move an account that already
        // works for another company without anyone noticing.
        if ($this->belongsToAnotherCompany($existingUser, $invitation)) {
            return view('invitations.accept', [
                'invalid' => false,
                'otherCompany' => true,
                'invitation' => $invitation,
                'token' => $token,
            ]);
        }

        // Existing account that isn't signed in: send them back here after login.
        if ($existingUser && ! Auth::check()) {
            session()->put('url.intended', route('invitations.accept', $token));
        }

        return view('invitations.accept', [
            'invalid' => false,
            'wrongAccount' => false,
            'invitation' => $invitation,
            'existingUser' => $existingUser,
            'isNewUser' => $existingUser === null,
            'token' => $token,
            'invitableRoles' => \App\Models\CompanyRole::withoutGlobalScope('company')->where('company_id', $invitation->company_id)->pluck('name', 'key'),
        ]);
    }

    /**
     * True when the invited email already has an account linked to a different company.
     */
    private function belongsToAnotherCompany(?User $user, Invitation $invitation): bool
    {
        return $user
            && $user->company_id
            && (int) $user->company_id !== (int) $invitation->company_id;
    }

    /**
     * POST /invitations/{token}/complete
     * Finalizes the invitation: either links an existing account to the company,
     * or creates a brand new account, always assigning the SAME company_id as the inviter.
     */
    public function complete(CompleteInvitationRequest $request, string $token)
    {
        $invitation = Invitation::findValidByRawToken($token);

        if (! $invitation) {
            return redirect()->route('invitations.accept', $token)
                ->withErrors(['token' => 'This invitation link is invalid or has expired.']);
        }

        $existingUser = User::where('email', $invitation->email)->first();

        if ($existingUser && Auth::check() && Auth::id() !== $existingUser->id) {
            abort(403, 'This invitation was sent to a different email address.');
        }

        // An existing account must sign in before the access is added to it.
        if ($existingUser && ! Auth::check()) {
            session()->put('url.intended', route('invitations.accept', $token));

            return redirect()->route('login', ['email' => $invitation->email])
                ->withErrors(['email' => 'Please sign in to accept your invitation.']);
        }

        if ($this->belongsToAnotherCompany($existingUser, $invitation)) {
            return redirect()->route('invitations.accept', $token);
        }

        $user = DB::transaction(function () use ($request, $invitation, $existingUser) {
            if ($existingUser) {
                // Existing account: link it to the inviting company with the confirmed role/position.
                $existingUser->update([
                    'email_verified_at' => $existingUser->email_verified_at ?? now(),
                    'company_id' => $invitation->company_id,
                    'role'       => $invitation->role,
                    'position'   => $request->input('position'),
                ]);
                $user = $existingUser;
            } else {
                // No account yet: create one now, linked to the SAME company_id as the inviter.
                $user = User::create([
                    'company_id' => $invitation->company_id,
                    'name'       => $request->input('name'),
                    'email'      => $invitation->email,
                    'password'   => Hash::make($request->input('password')),
                    // The role is set by the person who sent the invite, not by the invitee.
                    'role'       => $invitation->role,
                    'position'   => $request->input('position'),
                    // The invite link was delivered to this mailbox, so the address is confirmed.
                    'email_verified_at' => now(),
                ]);
            }

            $invitation->update([
                'status'      => 'accepted',
                'accepted_at' => now(),
            ]);

            return $user;
        });

        Auth::login($user);

        return redirect()->route('profile.edit')
            ->with('success', 'Welcome! Your account is now linked to the company.');
    }
}
