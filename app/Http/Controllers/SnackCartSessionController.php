<?php

namespace App\Http\Controllers;

use App\Models\ReadyToEatMealSession;

// Snack Cart Sessions: the session pages for the second kind (see the parent). There is no
// "announce ready" route: a snack cart order is ready from the moment it is placed.
class SnackCartSessionController extends ReadyToEatMealSessionController
{
    protected const TYPE = ReadyToEatMealSession::SNACK_CART;
}
