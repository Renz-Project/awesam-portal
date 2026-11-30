<?php

namespace App\Http\Controllers;
use App\Location;
use App\UserLocation;
use App\Client;
use App\ClientAttachment;
use App\ClientLocation;
use App\ClientTransaction;
use App\Product;
use Illuminate\Http\Request;
use RealRashid\SweetAlert\Facades\Alert;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;


class ClientController extends Controller
{
    //
    public function search(Request $request)
    {
        $selectedLocation = $request->selectedLocation;
        $locationIds = auth()->user()->locations->pluck('id');
        $term = $request->get('q');
        // return $locationIds;
        $clients = Client::where(function ($q) use ($term) {
                $q->where('first_name', 'like', "%{$term}%")
                  ->orWhere('middle_name', 'like', "%{$term}%")
                  ->orWhere('last_name', 'like', "%{$term}%");
            })
            ->whereHas('locations', function ($query) use ($locationIds, $selectedLocation) {
                $query->whereIn('locations.id', $locationIds);

                if ($selectedLocation) {
                    $query->where('locations.id', $selectedLocation);
                }
            })
            ->orderBy('last_name')
            ->limit(100)
            ->get();

        return response()->json($clients);
    }
    public function index(Request $request)
    {
        $locations = auth()->user()->locations;
        $locationIds = $locations->pluck('id');

        $query = Client::whereHas('locations', function ($q) use ($locationIds) {
            $q->whereIn('locations.id', $locationIds);
        })->with('locations');

        // 🔹 Filter by location
        if ($request->filled('location_id')) {
            $query->whereHas('locations', function ($q) use ($request) {
                $q->where('locations.id', $request->location_id);
            });
        }

        // 🔹 Search by name, email, or contact
       if ($request->filled('first_name')) {
            $query->where('first_name', 'like', "%{$request->first_name}%");
        }

        if ($request->filled('last_name')) {
            $query->where('last_name', 'like', "%{$request->last_name}%");
        }

        $clients = $query->paginate(10);

        return view('clients.index', compact('locations', 'clients'));
    }
    public function store(Request $request)
    {
        // dd($request->all());
        $client = new Client;
        $client->first_name = $request->first_name;
        $client->middle_name = $request->middle_name;
        $client->last_name = $request->last_name;
        $client->save();
        foreach($request->locations as $location)
        {
            $client_location = new ClientLocation;
            $client_location->client_id = $client->id;
            $client_location->location_id = $location;
            $client_location->save();
        }
         Alert::success('Successfully Encoded')->persistent('Dismiss');
          return redirect("client/{$client->id}");
      
    }

    public function view(Request $request,$id)
    {
        $products = Product::select('id', 'product_name', 'unit_price')->get();
        $selectedLocation = ClientLocation::where('client_id',$id)->orderBy('id','desc')->first()->location_id;
        // dd($selectedLocation);
        $client = Client::with('locations')->findOrfail($id);
        $locations = auth()->user()->locations;
         return view('clients.view',
        array(
            'client' => $client,
            'locations' => $locations,
            'selectedLocation' => $selectedLocation,
            'products' => $products,
        ));
    }
    public function viewAttachment(Request $request,$id)
    {
        
        $attachment = ClientAttachment::findOrFail($id);
        $filePath = $attachment->file;
        // Legacy transaction uploads store /attachments/filename in this column.
        $relativePath = ltrim(str_replace('\\', '/', $filePath), '/');
        $localPaths = array_unique([
            $relativePath,
            'uploads/' . $relativePath,
            'attachments/' . basename($relativePath),
        ]);

        foreach ($localPaths as $localPath) {
            if (preg_match('#^(uploads/client-attachments/|client-attachments/|attachments/)[^/\\\\]+$#', $localPath)
                && is_file(public_path($localPath))) {
                return redirect(url($localPath));
            }
        }

        // Local attachments must not depend on an available S3 connection.
        if (strpos($relativePath, 'uploads/client-attachments/') === 0
            || strpos($relativePath, 'attachments/') === 0) {
            return $this->documentErrorResponse($attachment, 404);
        }

        try {
            $disk = Storage::disk('s3');
            // The older SDK's exists() hides credential errors as missing files.
            // Adapter metadata preserves AWS failures while returning false for 404.
            if ($disk->getDriver()->getAdapter()->getMetadata($filePath)) {
                $url = $disk->temporaryUrl($filePath, now()->addMinutes(5));
                return redirect($url);
            }
        } catch (\Exception $exception) {
            Log::warning('S3 attachment viewing failed.', ['attachment_id' => $id]);

            return $this->documentErrorResponse($attachment, 503);
        }

        return $this->documentErrorResponse($attachment, 404);
    }

    private function documentErrorResponse($attachment, $status)
    {
        return response()->view('errors.document-unavailable', [
            'documentName' => $attachment->document_name,
            'clientId' => $attachment->client_id,
            'attachmentId' => $attachment->id,
            'status' => $status,
        ], $status);
    }
    public function destroyAttachment($id)
    {
        $attachment = ClientAttachment::findOrFail($id);

        // Optional: delete file from storage
        // Storage::delete($attachment->file_path);

        $attachment->delete();

        Alert::success('Successfully Deleted')->persistent('Dismiss');
        return back();
    }
    public function updateLocation(Request $request,$id)
    {
   
        $user_locations = ClientLocation::where('client_id',$id)->delete();
        //  dd($user_locations);
        foreach($request->locations as $location)
        {
            $new_location = new ClientLocation;
            $new_location->location_id = $location;
            $new_location->client_id = $id;
            $new_location->save();
        }

        Alert::success('Successfully Update')->persistent('Dismiss');
        return back();
    }
    public function upload(Request $request,$id)
    {
        $request->validate(['file' => 'required|file']);

        $client = new ClientAttachment;
        $client->client_id = $id;

        $file = $request->file('file');
        try {
            $path = Storage::disk('s3')->put('client-attachments', $file);
        } catch (\Exception $exception) {
            $path = false;
        }

        if (!$path) {
            Log::warning('S3 attachment upload failed; using the public uploads directory.', [
                'client_id' => $id,
            ]);

            $directory = 'uploads/client-attachments';
            // Keep an opaque filename and avoid executable upload extensions.
            $filename = bin2hex(random_bytes(20)) . '.' . ($file->guessExtension() ?: 'bin');
            $file->move(public_path($directory), $filename);
            $path = $directory . '/' . $filename;
        }

        $file_name = $path;
        $client->document_name = $file->getClientOriginalName();
        $client->file = $file_name;
        $client->save();


        Alert::success('Successfully Uploaded')->persistent('Dismiss');
        return back();
    }
    public function updateInformation(Request $request,$id)
    {
        // dd($request->all());
        $client = Client::findOrFail($id);
      $client->first_name       = $request->first_name;
        $client->middle_name      = $request->middle_name;
        $client->last_name        = $request->last_name;
        $client->nickname         = $request->nickname;
        $client->birth_date        = $request->birthdate;
        $client->sex              = $request->sex;
        $client->religion         = $request->religion;
        $client->nationality      = $request->nationality;
        $client->home_address     = $request->home_address;
        $client->home_number      = $request->home_number;
        $client->occupation       = $request->occupation;
        $client->office_number    = $request->office_number;
        $client->fax_number       = $request->fax_number;
        $client->mobile_number     = $request->phone_number;
        $client->email_address    = $request->email_address;
        $client->dental_insurance = $request->dental_insurance;
        $client->effective_date   = $request->effective_date;

        $client->save();


        Alert::success('Successfully Updated')->persistent('Dismiss');
        return back();
    }
    public function changeAvatar(Request $request,$id)
    {
        // dd($request->all());
        $client = Client::findOrFail($id);
        $client->avatar = $request->image_data;
        $client->save();
        
        Alert::success('Successfully Updated')->persistent('Dismiss');
        return back();
    }
    public function merge(Request $request)
    {
        abort_unless(auth()->user()->role == 'Super Admin', 403);

        $request->validate([
            'primary_client_id' => 'required|integer|exists:clients,id',
            'duplicate_client_id' => 'required|integer|exists:clients,id|different:primary_client_id',
        ]);

        $locationIds = auth()->user()->locations->pluck('id');

        $primaryClient = Client::whereHas('locations', function ($query) use ($locationIds) {
                $query->whereIn('locations.id', $locationIds);
            })
            ->findOrFail($request->primary_client_id);

        $duplicateClient = Client::whereHas('locations', function ($query) use ($locationIds) {
                $query->whereIn('locations.id', $locationIds);
            })
            ->findOrFail($request->duplicate_client_id);

        DB::transaction(function () use ($primaryClient, $duplicateClient) {
            ClientTransaction::where('client_id', $duplicateClient->id)
                ->update(['client_id' => $primaryClient->id]);

            ClientAttachment::where('client_id', $duplicateClient->id)
                ->update(['client_id' => $primaryClient->id]);

            $primaryLocationIds = ClientLocation::where('client_id', $primaryClient->id)
                ->pluck('location_id')
                ->toArray();

            $duplicateLocationIds = ClientLocation::where('client_id', $duplicateClient->id)
                ->pluck('location_id');

            foreach ($duplicateLocationIds as $locationId) {
                if (! in_array($locationId, $primaryLocationIds)) {
                    $clientLocation = new ClientLocation;
                    $clientLocation->client_id = $primaryClient->id;
                    $clientLocation->location_id = $locationId;
                    $clientLocation->save();
                }
            }

            ClientLocation::where('client_id', $duplicateClient->id)->delete();
            $duplicateClient->delete();
        });

        Alert::success(
            'Clients Merged',
            $duplicateClient->last_name . ', ' . $duplicateClient->first_name . ' was merged into ' . $primaryClient->last_name . ', ' . $primaryClient->first_name
        )->persistent('Dismiss');

        return redirect('/clients');
    }
    public function deleteClient($id)
    {
        $client = Client::findOrFail($id);

        // If you want to delete attachments as well:
        // foreach ($client->attachments as $a) {
        //     $a->delete();
        // }

        $client->delete();
        Alert::success('Successfully Deleted')->persistent('Dismiss');
        return redirect('/clients');
    }
  public function export(Request $request)
{
    $clients = Client::with(['locations', 'transactions'])
        ->when($request->location_id, function ($q) use ($request) {
            $q->whereHas('locations', function ($qq) use ($request) {
                $qq->where('locations.id', $request->location_id);
            });
        })
        ->when($request->first_name, function ($q) use ($request) {
            $q->where(function ($qq) use ($request) {
                $qq->where('first_name', 'like', "%{$request->first_name}%");
            });
        })
         ->when($request->last_name, function ($q) use ($request) {
            $q->where(function ($qq) use ($request) {
                $qq->where('last_name', 'like', "%{$request->last_name}%");
            });
        })
        ->get(); // ✅ EXPORT ALL (no pagination)

    $filename = 'clients_' . now()->format('Ymd_His') . '.csv';

    return response()->streamDownload(function () use ($clients) {

        $handle = fopen('php://output', 'w');

        // CSV Header
        fputcsv($handle, [
            'Name',
            'Birth Date',
            'Gender',
            'Last Transaction',
            'Locations'
        ]);

        foreach ($clients as $client) {
            fputcsv($handle, [
                $client->last_name . ', ' . $client->first_name,
                optional($client->birth_date)->format('Y-m-d'),
                $client->sex,
                optional($client->transactions->sortByDesc('created_at')->first())->created_at,
                $client->locations->pluck('name')->implode(', ')
            ]);
        }

        fclose($handle);
    }, $filename, [
        'Content-Type' => 'text/csv',
    ]);
}
}
