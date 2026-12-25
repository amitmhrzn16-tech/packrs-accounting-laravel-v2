<?php
// Made-up rider for the simulator.
use App\Models\{Company,Currency,Staff,User};
use Illuminate\Support\Facades\Hash;
$admin = User::create(['name'=>'Admin','email'=>'admin@example.test','password_hash'=>Hash::make('StrongPass!234'),'role'=>'super_admin','password_changed_at'=>now()]);
$npr = Currency::where('code','NPR')->firstOrFail();
$c = Company::create(['name'=>'Rider Co','base_currency_id'=>$npr->id,'currency'=>'NPR','fiscal_year_start_month'=>4,'created_by_id'=>$admin->id]);
Staff::create(['company_id'=>$c->id,'name'=>'Ravi Rider','email'=>'ravi@example.test','phone'=>'9812345678','position'=>'rider','is_active'=>true,'can_login'=>true,'password'=>'RiderPass!234','created_by'=>$admin->id]);
echo "seeded\n";
