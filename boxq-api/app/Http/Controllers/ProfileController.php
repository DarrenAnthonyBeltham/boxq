<?php

namespace App\Http\Controllers;

use App\Http\Requests\Profile\UpdatePasswordRequest;
use App\Http\Requests\Profile\UpdatePreferencesRequest;
use App\Http\Requests\Profile\UploadAvatarRequest;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! Hash::check($request->validated('current_password'), (string) $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The provided current password does not match our records.'],
            ]);
        }

        $user->password = $request->validated('new_password');
        $user->save();

        $user->tokens()->delete();

        return response()->json(['message' => 'Password updated successfully. Please sign in again.']);
    }

    public function uploadAvatar(UploadAvatarRequest $request): JsonResponse
    {
        $user = $request->user();

        if ($user->avatar) {
            Storage::disk('public')->delete(str_replace('/storage/', '', $user->avatar));
        }

        $path = $request->file('avatar')->store('avatars', 'public');

        $user->avatar = '/storage/'.$path;
        $user->save();

        return response()->json([
            'message' => 'Avatar updated successfully',
            'user' => new UserResource($user),
        ]);
    }

    public function updatePreferences(UpdatePreferencesRequest $request): JsonResponse
    {
        $user = $request->user();
        $preferences = $user->preferences ?? [];

        $user->preferences = array_merge($preferences, [
            'email_on_status' => (bool) $request->validated('preferences.email_on_status'),
            'email_on_new' => (bool) $request->validated('preferences.email_on_new'),
        ]);
        $user->save();

        return response()->json([
            'message' => 'Preferences updated successfully',
            'user' => new UserResource($user),
        ]);
    }
}
