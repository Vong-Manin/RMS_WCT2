<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Room;

class RoomController extends Controller
{
    // get all rooms
    public function index()
    {
        $rooms = Room::all();
        return response() ->json([
            'success' => true,
            'message' => 'Rooms retrieved successfully',
            'data' => $rooms
        ], 200);
    }

    /**
     * create a new room in storage.
     */
    public function store(Request $request)
    {
        // Validate the input data
        $validated = $request -> validate([
            'name' => 'required|string|max:255',
            'type' => 'required|string|max:100',
            'description' => 'nullable|string',
            'price_per_night' => 'required|numeric|min:0',
            'capacity' => 'required|integer|min:1',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'status' => 'sometimes|in:available,unavailable',
        ]);

        // Upload the image if provided
        if($request->hasFile ('image')){
            $validated['image'] = $request->file('image')->store('rooms', 'public');
        }

        // create room in database
        $room = Room::create($validated);

        //Return JSON response
        return response()->json([
            'success' => true,
            'message' => 'Room created successfully',
            'data' => $room,
        ], 201);
    }

    // Get one room by id
    public function show(string $id)
    {
         $room = Room::findOrFail($id);
         return response()->json([
            'success' => true,
            'message' => 'Room retrieved successfully',
            'data' => $room
            ], 200);
    }

    /**
     * Update a room.
     */
    public function update(Request $request, string $id)
    {
        // next step: validate the request data
    }

    /**
     * Delete a room
     */
    public function destroy(string $id)
    {
        //next step: delete the room by id
    }
}
