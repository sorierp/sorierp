<!--
Documentación de SORI
FILE: README.md
-->

# [Sori ERP](https://github.com/sorierp)

[![status-experimental](https://img.shields.io/badge/status-experimental-orange.svg)](https://github.com/sorierp)

<b>SORI</b> (Sistema de Operaciones y Recursos Integrales) es un sistema web de facturación, inventario, contabilidad y nómina. Atiende a varios clientes desde una sola instalación. Cada cliente tiene su propio acceso y su propia base de datos, por lo que los datos nunca se mezclan. Puede cargar un cliente desde una base Access anterior, para migrar sin traumatismos. Dirigido exclusivamente a pequeñas y medianas empresas de Latinoamérica. Objetivo: reemplazar PuntoSoftware y migrar de forma transparente hacia Sori ERP de código abierto. Solo en español.

[<img src="img/sori.png" width="100%" alt="Página de ingreso de SORI">](https://sorierp.com)

<!-- markdownlint-disable MD033 -->

## REQUISITOS

---

### Compatibilidad

Solo probado en Ubuntu 24.04/26.04 LTS. Otras versiones o distribuciones no están probadas y se usan bajo tu responsabilidad.

### Red

Se necesita Internet para instalar paquetes, y el navegador solicita la hoja de iconos de Font Awesome a <code>cdnjs.cloudflare.com</code>. La interfaz escucha en <code>127.0.0.1:10600</code>, por lo que no es accesible desde la LAN salvo que lo cambies.

### Software

| Componente | Descripción |
|---|---|
| Apache 2.4 | Servidor web con PHP como módulo. |
| PHP 8.3 | Con la extensión de base de datos y la línea de comandos. |
| MariaDB 10.11 | Una base de control y una base por cliente. |
| mdbtools | Lee las bases Access anteriores. |

> El instalador agrega los paquetes que falten. Los paquetes ya instalados se reutilizan.

## ESTRUCTURA DEL REPOSITORIO

---

```text
sori/
├── sorinstalar.sh                  # instalador, actualizador y desinstalador
├── bd/
│   ├── esquema.sql                 # estructura de la base del cliente (sin datos)
│   └── control.sql                 # tablas de control: clientes, usuarios, intentos de ingreso
├── herramientas/
│   ├── sorimigrar.php              # carga un cliente desde una base Access (.mdb)
│   ├── sorirespaldo.sh             # respaldo de las bases de datos y la configuración
│   └── sorientorno.sh              # lector de sori.env para el respaldo
├── img/
│   └── sori.png                    # página de ingreso
└── web/
    ├── aplicacion/                 # código, fuera de la raíz web
    │   ├── biblioteca.php          # configuración, sesiones e ingreso
    │   ├── modulos.php             # lista de módulos y su área
    │   ├── pantallas.php           # qué lista, busca y abre cada módulo
    │   ├── consultas_modulos.php   # pantallas de solo lectura de los demás módulos
    │   ├── escritura.php           # quién puede escribir, consultas, verificaciones comunes y guardado de cotizaciones
    │   ├── factura.php             # guardar y anular la factura de venta: reglas, existencias y contabilidad
    │   ├── abono.php               # el abono recibido en una factura a crédito
    │   ├── devolucion_venta.php    # la devolución de cliente en una factura
    │   ├── compra.php              # la compra a un proveedor
    │   ├── devolucion_compra.php   # la devolución de mercancía a un proveedor
    │   ├── pago_proveedor.php      # el pago hecho a un proveedor en una compra a crédito
    │   ├── pedido.php              # el pedido a un proveedor
    │   ├── tercero.php             # crear y editar un cliente, proveedor o empleado
    │   ├── producto.php            # crear y editar un producto o servicio con sus precios
    │   ├── informes.php            # informes de solo lectura
    │   ├── informe_exportar.php    # descargas en Excel y PDF
    │   ├── contabilidad.php        # comprobantes manuales y bloqueos de período
    │   └── vistas/                 # páginas
    └── publico/                    # raíz web
        ├── index.php               # único punto de entrada
        └── recursos/               # hoja de estilos y scripts
```

### Rutas instaladas adicionales

```text
etc/
├── apache2/
│   ├── sites-available/
│   │   └── sori.conf               # sitio en 127.0.0.1:10600 [0644 root:root]
│   └── sites-enabled/
│       └── sori.conf               # enlace a ../sites-available/sori.conf
└── sori/                           # carpeta de configuración [0750 root:www-data]
    └── sori.env                    # configuración generada [0640 root:www-data]

var/
└── www/
    └── sori/                       # código instalado [0755 root:root]
        ├── aplicacion/
        ├── bd/
        ├── publico/
        └── herramientas/
```

## CÓMO USAR

---

| Comando | Descripción |
|---|---|
| `sudo bash sorinstalar.sh` | Muestra el menú. |
| `sudo bash sorinstalar.sh --instalar` | Instala SORI. |
| `sudo bash sorinstalar.sh --actualizar` | Instala los paquetes que falten y reemplaza el código. La configuración y los datos de los clientes se conservan. |
| `sudo bash sorinstalar.sh --desinstalar` | Desinstala SORI. |
| `sudo php /var/www/sori/herramientas/sorimigrar.php --cliente CODIGO --nombre "NOMBRE" --mdb ARCHIVO.mdb` | Crea un cliente y copia todos sus datos desde una base Access anterior, tal cual. |
| `sudo php /var/www/sori/herramientas/sorimigrar.php --cliente CODIGO --nombre "NOMBRE" --mdb ARCHIVO.mdb --anonimizar` | Solo para demostraciones: reemplaza los datos de identidad y contacto de terceros, y omite los accesos anteriores, el registro de auditoría y las tablas de informes. |
| `sudo php /var/www/sori/herramientas/sorimigrar.php --cliente CODIGO --nombre "NOMBRE" --mdb ARCHIVO.mdb --reemplazar` | Borra primero la base del cliente y la carga de nuevo. |
| `sudo bash /var/www/sori/herramientas/sorirespaldo.sh` | Respalda ahora las bases de datos y la configuración. |
| `sudo apt-get remove --auto-remove mdbtools` | Retira el lector de Access cuando terminen las migraciones. |

> El instalador muestra una línea por cada hecho, con el mismo texto en `sorinstalar.log`, junto al script. La contraseña del usuario de plataforma `admin` se muestra una sola vez.
> Cada cliente migrado recibe su propio usuario, con el nombre del código del cliente, y su contraseña también se muestra una sola vez.
> Abre `http://127.0.0.1:10600` e inicia sesión.

> **⚠️ ADVERTENCIA -- Datos de migración:** `--anonimizar` reemplaza números de identificación, nombres, direcciones, teléfonos y correos de terceros, y deja en blanco las claves, tokens y licencias de la empresa. Los campos de texto libre, como las notas de factura, no se depuran. Sin `--anonimizar`, los datos se copian tal cual, incluidos los números de identificación reales.

## ALCANCE

---

| ALCANCE |
|---|
| <ul><li>Varios clientes en una instalación, cada uno con su acceso y su base de datos.</li><li>Una página de inicio con una pestaña por área: Catálogos, Ventas, Almacén, Tesorería, Contabilidad, Personal y Servicios. La interfaz está solo en español.</li><li>Los 29 módulos listan y buscan sus registros. Las pantallas con clave única abren registros individuales. Solo los usuarios con el rol editor pueden escribir, y por ahora solo cotizaciones, facturas de venta (y su anulación), abonos recibidos, devoluciones de clientes, compras y devoluciones a proveedores; todo lo demás es de solo lectura.</li><li>Carga de una empresa desde una base Access anterior, con anonimización opcional.</li><li>Un usuario de plataforma que lista los clientes sin ver sus datos.</li></ul> |
| **FUERA DE ALCANCE** |
| <ul><li>Editar y eliminar registros, el flujo de facturación electrónica (incluidas las notas crédito electrónicas), asientos contables distintos de los de ventas, abonos recibidos, devoluciones y compras, y liquidación de nómina: aún no implementados. Las cotizaciones, las facturas de venta, los abonos recibidos, las devoluciones de clientes, las compras y las devoluciones a proveedores son los únicos registros que se pueden crear.</li><li>Pantallas para crear o editar clientes y usuarios: los crean el instalador y la herramienta de migración.</li><li>Recuperación de contraseñas.</li><li>HTTPS: lo aporta el túnel.</li><li>Iniciar sesión con los usuarios anteriores: se copian solo como datos.</li><li>Las consultas guardadas de la base anterior, que alimentan sus informes: aún no se migran.</li><li>Las fechas y los importes se conservan como texto, igual que en la base anterior.</li></ul> |

## CÓMO FUNCIONA

---

### Clientes y separación de datos

<ul><li>La base de control <code>sori</code> guarda los clientes, sus usuarios y los intentos de acceso fallidos.</li><li>Cada cliente tiene su propia base, llamada <code>sori_</code> seguido del código del cliente. Tiene la misma estructura que la base anterior.</li><li>Al iniciar sesión, el usuario queda ligado a un cliente. Desde ese momento, cada página lee solo la base de ese cliente.</li><li>Un cliente desactivado no puede iniciar sesión.</li><li>El usuario de plataforma <code>admin</code> no pertenece a ningún cliente. Solo ve la lista de clientes.</li><li>La aplicación se conecta a la base con un usuario que puede leer y escribir datos, no cambiar la estructura.</li></ul>

### Protección del ingreso

<ul><li>Las contraseñas se guardan cifradas, nunca en texto plano.</li><li>Tras 5 intentos fallidos desde la misma dirección, el acceso se bloquea 10 minutos.</li><li>Los formularios llevan un token que impide solicitudes enviadas desde otros sitios.</li><li>Una sesión caduca tras 2 horas sin actividad.</li><li>Detrás del túnel de Cloudflare, la dirección del visitante se toma del encabezado del túnel.</li><li>Los límites están en <code>/etc/sori/sori.env</code>: <code>SESION_TIEMPO_MAX</code> (segundos, 7200), <code>INGRESO_INTENTOS_MAX</code> (5), <code>INGRESO_VENTANA_MINUTOS</code> (10), <code>INGRESO_INTENTOS_DIAS</code> (1) y <code>DETALLE_FILAS_LIMITE</code> (filas por tabla hija, 500). El instalador escribe estos valores por defecto. La actualización nunca toca <code>sori.env</code>; una clave ausente usa su valor por defecto.</li><li>El instalador escribe además <code>ZONA_HORARIA</code>, la zona horaria del servidor, leída con <code>timedatectl</code>. Todas las fechas que Sori escribe la siguen. Si el instalador no puede leer la zona horaria, se detiene. Una clave ausente usa UTC.</li></ul>

### Escritura de registros

<ul><li>Los permisos salen de los grupos del usuario: cada grupo tiene permisos por módulo (consultar, grabar, borrar, imprimir, reimprimir, anular, cambiar bodega y cambiar lista de valor) y el usuario puede lo que alguno de sus grupos permite. Un usuario sin grupos conserva su rol: el administrador del cliente puede todo, el editor puede todo menos administrar la seguridad y los demás consultan e imprimen. El administrador del cliente usa el botón <i>Seguridad</i> para crear usuarios y grupos, marcar permisos y traer los grupos del programa anterior. El usuario de plataforma no ve datos de cliente.</li><li>Para dar un rol sin usar la pantalla de seguridad: <code>UPDATE sori_usuarios SET rol='editor' WHERE usuario='NOMBRE';</code> en la base de control.</li><li>El módulo <i>Cotizaciones</i> muestra a un editor el botón <i>Nueva cotización</i>: prefijo, fecha, tercero, forma de pago, vendedor e ítems.</li><li>El servidor calcula todos los totales a partir de los ítems. Nada viene del navegador: el precio de un ítem cambia solo cuando el ítem lo permite, y un descuento se acepta solo cuando el ítem admite descuentos.</li><li>La cotización se escribe en las mismas tablas y con los mismos formatos de texto que la base anterior, así que el programa anterior puede leerla. El número es el siguiente de su prefijo, y dos usuarios nunca reciben el mismo.</li><li>Cada cotización se guarda en una sola transacción con una línea en la tabla de auditoría. Si algo falla, no se guarda nada.</li><li>El módulo <i>Facturas</i> tiene un botón <i>Nueva factura</i> con el mismo formulario. Antes de guardar, el servidor aplica las reglas que la empresa tiene activas: mes o día contable bloqueado, cupo de crédito, facturas vencidas, venta bajo el costo y existencias.</li><li>El número de la factura es el siguiente de su prefijo. Cuando el prefijo tiene rangos de resolución, el número debe caer dentro de un rango vigente, y aparece un aviso cuando quedan pocos números.</li><li>Guardar una factura también actualiza los totales de inventario. Cuando la empresa contabiliza en línea, crea el documento contable con el mismo número: ingreso, impuesto, costo, inventario y la cuenta de caja, de banco o de crédito. Cualquier otra forma de pago no tiene una cuenta verificada y se rechaza. Una empresa que contabiliza por lotes no recibe documento.</li><li>La factura no se envía a la autoridad tributaria: el flujo de facturación electrónica no está implementado.</li><li>Desde la factura, <i>Imprimir factura</i> abre la pantalla de formato: POST (tirilla de 80 mm), media carta o carta. Si la empresa maneja registradora, pregunta el valor recibido y muestra el cambio. La factura se abre en una pestaña nueva para imprimirla o guardarla como PDF, y queda marcada como impresa.</li><li>Una factura sin abonos, sin devoluciones y sin número electrónico se puede anular desde su página. Sigue en el listado con sus líneas y su total, marcada como anulada; las existencias se restituyen y su documento contable se elimina. Un mes contable bloqueado lo impide.</li><li>En una factura a crédito, <i>Registrar abono</i> abre el formulario del abono: fecha, valor, cuenta y prefijo del abono. El valor no puede superar el saldo, que es el total menos abonos y devoluciones. El número del abono es el siguiente de su prefijo y actualiza el valor pagado. Cuando la empresa contabiliza en línea y el prefijo tiene configuración contable, el abono crea su documento; de lo contrario se guarda y un aviso lo indica. Los descuentos y las retenciones en un abono no están soportados.</li><li>En una factura, <i>Devolución de cliente</i> pide la fecha, la forma de pago y la cantidad de cada ítem a devolver. No puede superar lo vendido y aún no devuelto. La devolución se numera por su tipo, los ítems vuelven a las existencias y, cuando la empresa contabiliza en línea, el documento contable debita las devoluciones en ventas y el impuesto y acredita la forma de pago. Se rechaza una factura enviada electrónicamente, o con descuento en la línea devuelta.</li><li>El módulo <i>Compras</i> tiene un botón <i>Nueva compra</i>: tipo de compra, fecha, proveedor, número de la factura del proveedor, forma de pago, porcentaje opcional de retención en la fuente y hasta ocho ítems con cantidad, costo unitario e impuesto. La misma factura de un proveedor no se puede ingresar dos veces. Los ítems entran a las existencias, se actualiza el último costo de compra de cada ítem y, cuando la empresa contabiliza en línea, el documento contable debita las cuentas de inventario y el impuesto y acredita la cuenta del proveedor menos la retención. Los descuentos, el flete, las otras retenciones y el costo promedio no están soportados.</li><li>En una compra, <i>Devolución a proveedor</i> devuelve parte o todos los ítems. No puede superar lo comprado y aún no devuelto, ni las existencias disponibles. Los ítems salen de las existencias y el documento contable es el reflejo de la compra, devolviendo la retención.</li></ul>

### Módulos

| Área | Módulos |
|---|---|
| Catálogos | Terceros, Productos |
| Ventas | Facturas, Resoluciones, Cotizaciones, Pedidos, Mesas, Bonos |
| Almacén | Compras, Inventario, Traslados, Solicitudes |
| Tesorería | Cobros, Pagos, Recaudo, Créditos, Conciliación |
| Contabilidad | Contabilidad, NIIF, Exógena, Depreciación, Presupuesto, Vencimientos |
| Personal | Nómina, Horarios |
| Servicios | Taller, Mantenimiento, Hotel, Certificados |

### Informes y contabilidad manual

| Función | Descripción |
|---|---|
| Informes | Abra **Informes** para consultar ventas facturadas (por período, cliente, vendedor, tipo de producto y factura), cartera, existencias, kardex, cuentas por pagar, cierre de caja, informe diario, comisiones de vendedores y compras por fecha. El <b>Consultador</b> permite armar consultas de solo lectura sobre las tablas del cliente, guardarlas y descargarlas en CSV. Filtre por fechas o código según el informe. Descargue el resultado en Excel o PDF. |
| Informes contables | El libro auxiliar lista los movimientos contabilizados. El balance de prueba y el balance general usan el ejercicio seleccionado. |
| Comprobantes manuales | Un editor puede registrar un comprobante equilibrado con tipos de documento manual activos y cuentas de movimiento. |
| Períodos contables | Un editor puede cerrar o reabrir un mes y bloquear o desbloquear un día. Ambos controles se aplican a las operaciones que verifican el período contable. |

### Migración

<ul><li>La migración se ofrece solo para clientes que tengan una base Access (<code>.mdb</code>). No se admite ningún otro origen.</li><li>Comando: <code>sudo php /var/www/sori/herramientas/sorimigrar.php --cliente CODIGO --nombre "NOMBRE" --mdb ARCHIVO.mdb</code></li><li>Crea la base del cliente con toda la estructura anterior, 305 tablas, y carga las filas de la empresa elegida. Las filas de otras empresas del mismo archivo se omiten. Usa <code>--empresa</code> para elegir la empresa; por defecto es 1.</li><li>Cada tabla se copia tal cual, incluidos los usuarios anteriores, el registro de auditoría y las tablas de trabajo de informes. No se omite nada.</li><li>Con <code>--anonimizar</code>, cada número de identificación se reemplaza por uno nuevo. Se usa el mismo número en todas las tablas, así que las facturas siguen coincidiendo con sus terceros. Se omiten los usuarios anteriores, el registro de auditoría y las tablas de informes.</li><li>Si una fila, una columna o una tabla no se puede cargar, se informa y el código de salida no es cero.</li><li>Muestra las filas cargadas por tabla.</li><li>Si la base del cliente ya existe, la herramienta se detiene. <code>--reemplazar</code> la borra primero.</li><li>Crea el usuario del cliente y muestra su contraseña una sola vez.</li></ul>

### Respaldo

<ul><li>El respaldo guarda un volcado de la base de control y de cada base de cliente, la carpeta <code>/etc/sori</code>, el sitio de Apache y el código instalado, en un solo archivo zip.</li><li>Las copias van a <code>/etc/bak/sori</code>. Se conservan las tres más recientes.</li><li>Una entrada mensual de cron, <code>/etc/cron.d/sori</code>, lo ejecuta. La actualización lo ejecuta antes de reemplazar el código y se detiene si falla. La desinstalación quita la entrada de cron y conserva las copias.</li><li>La clave <code>RESPALDO_DIR=/etc/bak/sori</code> en <code>sori.env</code> es obligatoria. Sin ella el respaldo no se ejecuta. El instalador la escribe; la actualización nunca toca <code>sori.env</code>, así que en una instalación existente agrega la clave tú.</li><li>Para restaurar una base, descomprime la copia y carga su volcado con <code>mariadb &lt; ARCHIVO.sql</code>.</li></ul>

### Instalación

<ul><li>No pregunta nada. Instala los paquetes que falten: <code>apache2</code>, <code>libapache2-mod-php</code>, <code>php-cli</code>, <code>php-mysql</code>, <code>mariadb-server</code>, <code>mariadb-client</code>, <code>mdbtools</code>, <code>curl</code>, <code>zip</code> y <code>cron</code>.</li><li>Crea <code>/var/www/sori</code> para el código y <code>/etc/sori</code> para la configuración.</li><li>Agrega el sitio de Apache <code>sori.conf</code>, que escucha solo en <code>127.0.0.1:10600</code>. Se conservan los ajustes existentes de Apache y MariaDB, y se recarga Apache.</li><li>Crea la base <code>sori</code> y el usuario de base de datos <code>sori</code>, que puede leer y escribir datos pero no cambiar la estructura.</li><li>Crea el usuario de plataforma <code>admin</code>.</li><li>Se detiene si el puerto está ocupado o si SORI ya está instalado.</li></ul>

### Actualización y desinstalación

<ul><li>La actualización instala los paquetes que falten, reemplaza el código en <code>/var/www/sori</code> y recarga Apache. Conserva <code>sori.env</code> y todas las bases.</li><li>La desinstalación elimina <code>/var/www/sori</code>, <code>/etc/sori</code> y el sitio de Apache, tras tu confirmación. La respuesta por defecto es no.</li><li>Las bases solo se borran si confirmas por segunda vez. La respuesta por defecto es no.</li><li>Los paquetes nunca se eliminan.</li></ul>

## ⚠️ ADVERTENCIA: ACCESO A LA RED

---

Este proyecto está diseñado para usarse en una red local (LAN). No cuenta con las medidas de seguridad necesarias para exponerlo directamente a Internet. Si se requiere acceso desde Internet, se recomienda utilizar un túnel bajo demanda en lugar de abrir puertos directamente. Así, el acceso se habilita cuando hace falta y el servidor no queda expuesto permanentemente.

**Túnel opcional:**
- [Cloudflare Tunnel con Zero Trust (recomendado)](https://raw.githubusercontent.com/maravento/vault/master/scripts/bash/cftunnel.sh)

## AVISO

---

<strong>Este repositorio</strong>
      <ul>
        <li>Puede incluir componentes de terceros.</li>
        <li>No acepta Pull Requests. Los cambios deben proponerse mediante Issues.</li>
        <li>Este proyecto no soporta retrocompatibilidad. Las nuevas versiones pueden requerir cambios de configuración o una reinstalación.</li>
      </ul>

## DESCARGO DE RESPONSABILIDAD

---

EL SOFTWARE SE PROPORCIONA «TAL CUAL», SIN GARANTÍA DE NINGÚN TIPO, EXPRESA O IMPLÍCITA, INCLUIDAS, ENTRE OTRAS, LAS GARANTÍAS DE COMERCIABILIDAD, IDONEIDAD PARA UN FIN PARTICULAR Y NO INFRACCIÓN. EN NINGÚN CASO LOS AUTORES O TITULARES DE LOS DERECHOS SERÁN RESPONSABLES DE RECLAMACIÓN, DAÑO U OTRA RESPONSABILIDAD, YA SEA EN UNA ACCIÓN CONTRACTUAL, EXTRACONTRACTUAL O DE OTRO TIPO, QUE SURJA DEL SOFTWARE, DE SU USO O DE OTRAS OPERACIONES CON EL SOFTWARE.
