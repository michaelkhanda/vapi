<?php

namespace App\Http\Controllers;

use App\Models\API1Users;
use Illuminate\Http\Request;
use App\CustomClasses\CustomHeaderAuth;
use Exception;

class API1UsersController extends Controller
{

    public function show(Request $request,$id)
    {
        if($request->hasHeader('Authorization-Token') && $request->header('Authorization-Token')!="" )
        {
            $user = new CustomHeaderAuth($request->header('Authorization-Token'));
            // BOLA fix: fetch the authenticated caller's own record, not just a count.
            $validuser = API1Users::where('username',$user->getUsername())->where('password',$user->getPassword())->first();

            if($validuser)
            {
                // BOLA fix: only return the caller's own record. Any other {id} gets 404 (not 403)
                // so the API does not confirm that the record exists.
                if((string)$validuser->id !== (string)$id)
                {
                    return response(json_encode(array("success"=>"false","cause"=>"notFound")), 404)
                    ->header('Content-Type', 'application/json');
                }

                return $validuser;
            }
            else
            {
                return response(json_encode(array("success"=>"false","cause"=>"usernameOrPasswordIncorrect")), 403)
                ->header('Content-Type', 'application/json');
            }

        }

        return response(json_encode(array("success"=>"false","cause"=>"authHeaderNotSet")), 403)
            ->header('Content-Type', 'application/json');
    }

    public function store(Request $request)
    {
        // try
        // {
            return API1Users::create(json_decode($request->getContent(), true));
        // }
        // catch(Exception $e)
        // {
        //     return response(json_encode($e),400)
        //         ->header('Content-Type', 'application/json');
        // }

        // return response(json_encode(array("success"=>"false")),400)
        //     ->header('Content-Type', 'application/json');
    }

    public function update(Request $request, $id)
    {

        if($request->hasHeader('Authorization-Token') && $request->header('Authorization-Token')!="" )
        {
            $user = new CustomHeaderAuth($request->header('Authorization-Token'));
            // BOLA fix: fetch the authenticated caller's own record, not just a count.
            $validuser = API1Users::where('username',$user->getUsername())->where('password',$user->getPassword())->first();

            if($validuser)
            {
                // BOLA fix: a user may only update their own record. Any other {id} gets 404 (not 403)
                // so the API does not confirm that the record exists.
                if((string)$validuser->id !== (string)$id)
                {
                    return response(json_encode(array("success"=>"false","cause"=>"notFound")), 404)
                    ->header('Content-Type', 'application/json');
                }

                $validuser->update($request->all());

                return $validuser;
            }
            else
            {
                return response(json_encode(array("success"=>"false","cause"=>"usernameOrPasswordIncorrect")), 401)
                ->header('Content-Type', 'application/json');
            }

        }

        return response(json_encode(array("success"=>"false","cause"=>"authHeaderNotSet")), 403)
            ->header('Content-Type', 'application/json');
    }


}
