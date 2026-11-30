<?php
if(!empty($_FILES['logo']['tmp_name'])){
 $ext=pathinfo($_FILES['logo']['name'],PATHINFO_EXTENSION);
 $name='logo_'.time().'.'.$ext;
 move_uploaded_file($_FILES['logo']['tmp_name'],__DIR__.'/uploads/'.$name);
 echo json_encode(['logo'=>$name]);
}
?><form method="post" enctype="multipart/form-data"><input type="file" name="logo"><button>Enviar logo</button></form>
